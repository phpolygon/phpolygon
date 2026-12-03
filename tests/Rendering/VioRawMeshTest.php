<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Geometry\SphereMesh;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\CellInstanceBuffers;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * Meshes registered packed ({@see MeshRegistry::registerPacked()}) reach the GPU
 * through raw `vio_mesh` strings when php-vio has them: the same pixels as the
 * array path, no float arrays built, and an unregistered mesh gives its GPU
 * buffers back.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioRawMeshTest extends TestCase
{
    private const W = 80;
    private const H = 60;
    private ?\VioContext $ctx = null;

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::W, self::H, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        // The renderer's own probe: there is no feature flag, and the raw strings came without any new function.
        if (!(new \ReflectionMethod(VioRenderer3D::class, 'rawMeshesSupported'))->invoke(new VioRenderer3D($ctx, self::W, self::H))) {
            $this->markTestSkipped('php-vio without raw vio_mesh strings');
        }
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MaterialRegistry::register('m', new Material(albedo: new Color(0.9, 0.4, 0.1), useEnvironmentMap: false));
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

    private function renderer(): VioRenderer3D
    {
        self::assertNotNull($this->ctx);
        $renderer = new VioRenderer3D($this->ctx, self::W, self::H);
        $renderer->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::Off, bloom: false, hdr: false, antiAliasing: AntiAliasing::Off));

        return $renderer;
    }

    private function image(VioRenderer3D $renderer, string $meshId): string
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(Mat4::identity(), Mat4::perspective(deg2rad(60.0), self::W / self::H, 0.1, 50.0)));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.6));
        $list->add(new DrawMesh($meshId, 'm', Mat4::translation(0.0, 0.0, -3.0)));
        $black = new Color(0.0, 0.0, 0.0);
        $renderer->renderToImage($list, self::W, self::H, $black);

        return $renderer->renderToImage($list, self::W, self::H, $black);
    }

    public function testARawMeshLooksLikeTheArrayMesh(): void
    {
        $renderer = $this->renderer();
        $data = SphereMesh::generate(1.0, 10, 14);
        MeshRegistry::register('arrays', $data);
        MeshRegistry::registerPacked('raw', PackedMeshData::fromMeshData($data));

        $a = $this->image($renderer, 'arrays');
        $b = $this->image($renderer, 'raw');

        self::assertSame($a, $b);
        self::assertNotSame(str_repeat("\0", strlen($a)), $a);
        self::assertSame(1, MeshRegistry::packedCount(), 'drawing a packed mesh did not unpack it');
        self::assertSame(1, MeshRegistry::materialisedCount(), 'only the array mesh is held as arrays');
    }

    public function testAMeshWithMoreThan65536VerticesGoesInWith32BitIndices(): void
    {
        $renderer = $this->renderer();
        $data = SphereMesh::generate(1.0, 260, 260);
        $packed = PackedMeshData::fromMeshData($data);
        self::assertTrue($packed->index32);
        MeshRegistry::register('arrays', $data);
        MeshRegistry::registerPacked('raw', $packed);

        self::assertSame($this->image($renderer, 'arrays'), $this->image($renderer, 'raw'));
        self::assertSame(1, MeshRegistry::packedCount());
    }

    public function testPreInterleavedBytesAreUsedAndReleased(): void
    {
        $renderer = $this->renderer();
        $data = BoxMesh::generate(1.4, 1.4, 1.4);
        $packed = PackedMeshData::fromMeshData($data);
        MeshRegistry::register('arrays', $data);
        MeshRegistry::registerPacked('raw', $packed, $packed->gpuVertexBytes());
        self::assertNotNull(MeshRegistry::gpuVertices('raw'));

        self::assertSame($this->image($renderer, 'arrays'), $this->image($renderer, 'raw'));
        self::assertNull(MeshRegistry::gpuVertices('raw'), 'the interleaved copy is dropped once uploaded');
    }

    public function testAnInstancedBatchOfAPackedMeshNeverUnpacksIt(): void
    {
        $renderer = $this->renderer();
        MeshRegistry::registerPacked('raw', PackedMeshData::fromMeshData(BoxMesh::generate(1.0, 1.0, 1.0)));
        $cells = new CellInstanceBuffers(sink: $renderer->createInstanceBufferSink());
        $cells->set('c', 'raw', 'm', pack('g16', 1, 0, 0, 0, 0, 1, 0, 0, 0, 0, 1, 0, 0.0, 0.0, -4.0, 1.0));

        $list = new RenderCommandList();
        $list->add(new SetCamera(Mat4::identity(), Mat4::perspective(deg2rad(60.0), self::W / self::H, 0.1, 50.0)));
        foreach ($cells->commands() as $cmd) {
            $list->add($cmd);
        }
        $renderer->renderToImage($list, self::W, self::H, new Color(0.0, 0.0, 0.0));

        self::assertSame(0, MeshRegistry::materialisedCount());
        self::assertSame(1, MeshRegistry::packedCount());
    }

    public function testUnregisterReturnsTheGpuMesh(): void
    {
        $renderer = $this->renderer();
        MeshRegistry::registerPacked('raw', PackedMeshData::fromMeshData(BoxMesh::generate(1.0, 1.0, 1.0)));
        $this->image($renderer, 'raw');

        $cache = new \ReflectionProperty(VioRenderer3D::class, 'meshCache');
        /** @var array<string, \VioMesh> $meshes */
        $meshes = $cache->getValue($renderer);
        self::assertArrayHasKey('raw', $meshes);
        $weak = \WeakReference::create($meshes['raw']);
        unset($meshes);

        MeshRegistry::unregister('raw');
        $list = new RenderCommandList();
        $list->add(new SetCamera(Mat4::identity(), Mat4::perspective(deg2rad(60.0), self::W / self::H, 0.1, 50.0)));
        $renderer->renderToImage($list, self::W, self::H, new Color(0.0, 0.0, 0.0));

        self::assertNull($weak->get(), 'the renderer dropped its VioMesh when the id was unregistered');
        self::assertArrayNotHasKey('raw', $cache->getValue($renderer));
    }

    public function testReRegisteringUnderTheSameIdReplacesTheGpuMesh(): void
    {
        $renderer = $this->renderer();
        MeshRegistry::registerPacked('raw', PackedMeshData::fromMeshData(BoxMesh::generate(1.0, 1.0, 1.0)));
        $before = $this->image($renderer, 'raw');
        MeshRegistry::unregister('raw');
        MeshRegistry::registerPacked('raw', PackedMeshData::fromMeshData(BoxMesh::generate(2.2, 2.2, 2.2)));

        self::assertNotSame($before, $this->image($renderer, 'raw'));
    }
}
