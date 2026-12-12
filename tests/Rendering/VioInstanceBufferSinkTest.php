<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\CellInstanceBuffers;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\InstanceBufferSink;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioInstanceBufferSink;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * The php-vio persistent instance buffer sink: the same pixels as packed strings
 * (also after edits), one GPU buffer per cell, batches addressed by first
 * instance, a released cell really lets go of its GPU buffers.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioInstanceBufferSinkTest extends TestCase
{
    private const W = 96;
    private const H = 64;
    private ?\VioContext $ctx = null;

    protected function setUp(): void
    {
        if (!VioInstanceBufferSink::available()) {
            $this->markTestSkipped('php-vio without vio_instance_buffer');
        }
        $ctx = VioTestContext::create(self::W, self::H, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        MaterialRegistry::register('red', new Material(albedo: new Color(1.0, 0.1, 0.1), useEnvironmentMap: false));
        MaterialRegistry::register('blue', new Material(albedo: new Color(0.1, 0.1, 1.0), useEnvironmentMap: false));
    }

    protected function tearDown(): void
    {
        MaterialRegistry::clear();
        MeshRegistry::clear();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    private static function matrix(float $x, float $y, float $scale = 0.6): string
    {
        return pack('g16', $scale, 0, 0, 0, 0, $scale, 0, 0, 0, 0, $scale, 0, $x, $y, -5.0, 1.0);
    }

    private function renderer(): VioRenderer3D
    {
        self::assertNotNull($this->ctx);
        $settings = new GraphicsSettings(shadowQuality: ShadowQuality::Off, bloom: false, hdr: false, antiAliasing: AntiAliasing::Off);
        $renderer = new VioRenderer3D($this->ctx, self::W, self::H);
        $renderer->applySettings($settings);

        return $renderer;
    }

    /** @param list<DrawMeshInstanced> $draws */
    private function image(VioRenderer3D $renderer, array $draws): string
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(Mat4::identity(), Mat4::perspective(deg2rad(60.0), self::W / self::H, 0.1, 50.0)));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.6));
        foreach ($draws as $d) {
            $list->add($d);
        }
        $black = new Color(0.0, 0.0, 0.0);
        $renderer->renderToImage($list, self::W, self::H, $black);

        return $renderer->renderToImage($list, self::W, self::H, $black);
    }

    /** Two batches in one cell: three red boxes and two blue ones. */
    private function fill(CellInstanceBuffers $cells): void
    {
        $red = self::matrix(-2.0, 0.0) . self::matrix(0.0, 0.0) . self::matrix(2.0, 0.0);
        $cells->set('c1', 'box', 'red', $red);
        $cells->set('c1', 'box', 'blue', self::matrix(-1.0, 1.4) . self::matrix(1.0, 1.4));
    }

    public function testTheSinkDrawsTheSamePixelsAsPackedStrings(): void
    {
        $renderer = $this->renderer();
        $plain = new CellInstanceBuffers();
        $this->fill($plain);
        $sink = $renderer->createInstanceBufferSink();
        self::assertInstanceOf(InstanceBufferSink::class, $sink);
        $persistent = new CellInstanceBuffers(sink: $sink);
        $this->fill($persistent);

        $cmds = $persistent->commands();
        self::assertCount(2, $cmds);
        self::assertTrue($cmds[0]->hasInstanceBuffer());
        self::assertSame($cmds[0]->instanceBuffer, $cmds[1]->instanceBuffer, 'one GPU buffer per cell');
        self::assertSame(0, $cmds[0]->firstInstance);
        self::assertGreaterThan(0, $cmds[1]->firstInstance, 'the second batch follows the first');

        $a = $this->image($renderer, $plain->commands());
        $b = $this->image($renderer, $cmds);
        self::assertSame($a, $b);
        self::assertNotSame(str_repeat("\0", strlen($a)), $a);
        self::assertGreaterThan(0, self::litPixels($a));
    }

    public function testEditsReachTheGpuAndMatchThePackedPath(): void
    {
        $renderer = $this->renderer();
        $plain = new CellInstanceBuffers();
        $persistent = new CellInstanceBuffers(sink: $renderer->createInstanceBufferSink());
        $this->fill($plain);
        $this->fill($persistent);
        $persistent->commands();

        foreach ([$plain, $persistent] as $c) {
            $c->replaceAt('c1', 'box', 'red', 1, self::matrix(0.0, -1.4, 0.9));
            $c->removeAt('c1', 'box', 'blue', 0);
        }
        self::assertSame($this->image($renderer, $plain->commands()), $this->image($renderer, $persistent->commands()), 'replace + remove');

        // Growth past the slot: the sink relocates the batch and must receive it whole.
        foreach ([$plain, $persistent] as $c) {
            for ($i = 0; $i < 3; $i++) {
                $c->append('c1', 'box', 'blue', self::matrix(-2.2 + $i * 2.2, -2.0, 0.4));
            }
        }
        $cmds = $persistent->commands();
        self::assertSame($this->image($renderer, $plain->commands()), $this->image($renderer, $cmds), 'append beyond the slot');
    }

    public function testBatchesOfOneCellShareOneChunkAndGrowthOpensASlotNotABuffer(): void
    {
        self::assertNotNull($this->ctx);
        $sink = new VioInstanceBufferSink($this->ctx, 65536);
        $cells = new CellInstanceBuffers(sink: $sink);
        for ($m = 0; $m < 40; $m++) {
            $cells->set('c1', 'box', "m{$m}", self::matrix(0.0, 0.0) . self::matrix(1.0, 0.0));
        }
        $cells->commands();
        $stats = $sink->stats();
        self::assertSame(1, $stats['groups']);
        self::assertSame(1, $stats['chunks'], '40 small batches of a cell fit one 64 KB buffer');
        self::assertSame(40, $stats['slots']);
        self::assertSame(40 * 128, $stats['uploadedBytes'], 'each batch uploaded once');

        $cells->set('c2', 'box', 'm0', self::matrix(0.0, 0.0));
        $cells->commands();
        self::assertSame(2, $sink->stats()['groups']);

        $uploaded = $sink->stats()['uploadedBytes'];
        $cells->append('c1', 'box', 'm0', self::matrix(2.0, 0.0));
        $cells->commands();
        self::assertSame($uploaded + 3 * 64, $sink->stats()['uploadedBytes'], 'growth writes the batch whole into a new slot (3 instances)');
        self::assertSame(2, $sink->stats()['groups']);
        self::assertSame(2, $sink->stats()['chunks'], 'one chunk per cell, growth stayed inside it');
    }

    public function testBatchedShadowSubmitDrawsTheSameShadows(): void
    {
        MeshRegistry::register('floor', BoxMesh::generate(30.0, 0.1, 30.0));
        MaterialRegistry::register('ground', new Material(albedo: new Color(0.5, 0.5, 0.5), roughness: 1.0));
        $renderer = new VioRenderer3D($this->ctx ?? throw new \LogicException('no context'), self::W, self::H);
        $renderer->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::High, bloom: false, hdr: false, antiAliasing: AntiAliasing::Off));
        $cells = new CellInstanceBuffers(sink: $renderer->createInstanceBufferSink());
        $this->fill($cells);

        $list = new RenderCommandList();
        $list->add(new SetCamera(Mat4::translation(0.0, -1.0, 0.0), Mat4::perspective(deg2rad(60.0), self::W / self::H, 0.1, 80.0)));
        $list->add(new SetDirectionalLight(new Vec3(-0.5, -1.0, -0.3), new Color(1.0, 1.0, 1.0), 2.0));
        $list->add(new DrawMesh('floor', 'ground', Mat4::translation(0.0, -2.0, -5.0)));
        foreach ($cells->commands() as $cmd) {
            $list->add($cmd);
        }
        $black = new Color(0.0, 0.0, 0.0);

        $direct = $renderer->renderToImage($list, self::W, self::H, $black);
        $renderer->setBatchedSubmit(true);
        if (!(new \ReflectionProperty(VioRenderer3D::class, 'batchedSubmit'))->getValue($renderer)) {
            // The gate (PHPOLYGON_PERF_BATCH_GATE) keeps batching off on a php-vio that does not report
            // caps['submit_batch_instances']: there is no batched path to compare.
            $this->markTestSkipped('php-vio does not report that vio_submit_batch honours instance records');
        }
        $batched = $renderer->renderToImage($list, self::W, self::H, $black);

        self::assertSame(md5($direct), md5($batched));
        self::assertGreaterThan(0, self::litPixels($direct));
    }

    public function testARemovedCellFreesItsGpuBuffer(): void
    {
        $renderer = $this->renderer();
        $cells = new CellInstanceBuffers(sink: $renderer->createInstanceBufferSink());
        $this->fill($cells);
        $cmds = $cells->commands();
        $this->image($renderer, $cmds);
        $weak = \WeakReference::create($cmds[0]->instanceBuffer);
        self::assertNotNull($weak->get());
        unset($cmds);

        $cells->removeCell('c1');
        $this->image($renderer, $cells->commands());
        self::assertNull($weak->get(), 'nothing in the renderer or the sink still holds the VioInstanceBuffer');
    }

    public function testWithoutTheFeatureTheCommandsStayPackedStrings(): void
    {
        // The plain path (no sink) is what every php-vio without vio_instance_buffer gets.
        $cells = new CellInstanceBuffers();
        $this->fill($cells);
        $cmd = $cells->commands()[0];
        self::assertFalse($cmd->hasInstanceBuffer());
        self::assertTrue($cmd->hasPackedMatrices());
    }

    private static function litPixels(string $rgba): int
    {
        $n = 0;
        for ($i = 0, $len = strlen($rgba); $i < $len; $i += 4) {
            if (ord($rgba[$i]) + ord($rgba[$i + 1]) + ord($rgba[$i + 2]) > 60) {
                $n++;
            }
        }

        return $n;
    }
}
