<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Animation\Pose;
use PHPolygon\Animation\PoseClip;
use PHPolygon\Animation\PoseLibrary;
use PHPolygon\Animation\PoseRig;
use PHPolygon\Component\DirectionalLight;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\SkinnedMeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedSkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshRegistry;
use PHPolygon\Geometry\SphereMesh;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawSkinnedMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\System\PosePlayerSystem;
use PHPolygon\System\SkinnedMeshRendererSystem;
use PHPolygon\System\Transform3DSystem;

/**
 * SkinnedMeshRendererSystem and the packed skinned upload on a real backend: the images
 * against the CPU-posed mesh and against the array upload. Hardware GPU run:
 * PHPOLYGON_TEST_VIO_BACKEND=d3d11|d3d12 PHPOLYGON_TEST_VIO_HARDWARE=1.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioSkinnedRendererTest extends TestCase
{
    private const SIZE = 96;

    private ?\VioContext $ctx = null;

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_model' => 6, 'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        $this->clearRegistries();
        PoseLibrary::registerRig('two', self::rig());
        PoseLibrary::registerClip('bent', PoseClip::keyframes([[0.0, Pose::degrees(['arm' => [0, 0, 80]])]]));
        MaterialRegistry::register('m', new Material(albedo: new Color(0.8, 0.5, 0.3), roughness: 1.0, useEnvironmentMap: false));
        MaterialRegistry::register('g', new Material(albedo: new Color(0.9, 0.9, 0.9), roughness: 1.0, useEnvironmentMap: false));
        MeshRegistry::register('ground', BoxMesh::generate(8.0, 0.1, 8.0));
    }

    protected function tearDown(): void
    {
        $this->clearRegistries();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    private function clearRegistries(): void
    {
        MaterialRegistry::clear();
        MeshRegistry::clear();
        SkinnedMeshRegistry::clear();
        ProcModeShaderRegistry::clear();
        PoseLibrary::clear();
    }

    private static function rig(): PoseRig
    {
        return (new PoseRig())
            ->joint('root', null, new Vec3(0.0, 0.0, 0.0))
            ->joint('arm', 'root', new Vec3(0.0, 0.0, 0.0));
    }

    private static function skinned(): SkinnedMeshData
    {
        $mesh = SphereMesh::generate(0.5, 16, 24);
        $influences = [];
        for ($i = 0; $i < $mesh->vertexCount(); $i++) {
            $w = max(0.0, min(1.0, ($mesh->vertices[$i * 3 + 1] + 0.2) / 0.4));
            $influences[] = $w <= 0.0 ? ['root' => 1.0] : ($w >= 1.0 ? ['arm' => 1.0] : ['root' => 1.0 - $w, 'arm' => $w]);
        }

        return SkinnedMeshData::fromInfluences($mesh, $influences, self::rig());
    }

    private function renderer(): VioRenderer3D
    {
        self::assertNotNull($this->ctx);
        $r = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
        $r->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::Medium, ambientOcclusion: ScreenSpaceAO::Off, antiAliasing: AntiAliasing::Off, bloom: false));
        if (!$r->skinningAvailable()) {
            $this->markTestSkipped('no vertex storage buffers on this backend');
        }

        return $r;
    }

    private static function camera(): SetCamera
    {
        return new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 2.0, 6.0), new Vec3(0.0, -0.3, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::orthographic(-2.0, 2.0, -2.0, 2.0, 1.0, 20.0),
        );
    }

    private static function sunDirection(): Vec3
    {
        return new Vec3(0.3, -1.0, -0.2);
    }

    /** @param list<object> $draws */
    private function image(VioRenderer3D $r, array $draws): string
    {
        $list = new RenderCommandList();
        $list->add(self::camera());
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.3));
        $list->add(new SetDirectionalLight(self::sunDirection(), new Color(1.0, 1.0, 1.0), 2.0));
        $list->add(new DrawMesh('ground', 'g', Mat4::translation(0.0, -1.5, 0.0)));
        foreach ($draws as $d) {
            $list->add($d);
        }

        return $r->renderToImage($list, self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
    }

    /**
     * The skinned commands the system emits for figures at $positions.
     *
     * @param list<Vec3> $positions
     * @return list<DrawSkinnedMesh>
     */
    private function emitted(array $positions, ?SkinnedMeshRendererSystem &$system = null, int $shadowLodOffset = 0): array
    {
        $world = new World();
        $list = new RenderCommandList();
        $world->addSystem(new PosePlayerSystem());
        $world->addSystem(new Transform3DSystem());
        $system = new SkinnedMeshRendererSystem($list);
        $system->shadowLodOffset = $shadowLodOffset;
        $world->addSystem($system);
        $world->createEntity()->attach(new DirectionalLight(direction: self::sunDirection(), color: new Color(1.0, 1.0, 1.0), intensity: 2.0));
        foreach ($positions as $p) {
            $e = $world->createEntity();
            $e->attach(new Transform3D(position: $p));
            $e->attach(new SkinnedMeshRenderer('body', 'm'));
            $e->attach(new PosePlayer('two', [], 'bent'));
        }
        $world->update(0.0);
        $list->add(self::camera());
        $world->render();
        $out = [];
        foreach ($list->getCommands() as $cmd) {
            if ($cmd instanceof DrawSkinnedMesh) {
                $out[] = $cmd;
            }
        }

        return $out;
    }

    private static function differingPixels(string $a, string $b): int
    {
        $n = 0;
        for ($i = 0, $len = strlen($a); $i < $len; $i += 4) {
            if (abs(ord($a[$i]) - ord($b[$i])) > 40) {
                $n++;
            }
        }

        return $n;
    }

    public function testTheSystemsDrawMatchesTheCpuPosedMesh(): void
    {
        $renderer = $this->renderer();
        $skin = self::skinned();
        SkinnedMeshRegistry::register('body', $skin, ['min' => [-0.8, -0.8, -0.8], 'max' => [0.8, 0.8, 0.8]]);
        MeshRegistry::register('cpu', $skin->skin($skin->palette(self::rig(), Pose::degrees(['arm' => [0, 0, 80]])->raw())));

        $cpu = $this->image($renderer, [new DrawMesh('cpu', 'm', Mat4::identity())]);
        $system = $this->image($renderer, $this->emitted([new Vec3(0.0, 0.0, 0.0)]));
        $empty = $this->image($renderer, []);

        self::assertGreaterThan(200, self::differingPixels($empty, $system), 'the figure shows up');
        self::assertLessThan(40, self::differingPixels($cpu, $system), 'body and shadow match the CPU reference');
    }

    public function testAnOffScreenFigureStillShadowsTheView(): void
    {
        $renderer = $this->renderer();
        SkinnedMeshRegistry::register('body', self::skinned(), ['min' => [-0.8, -0.8, -0.8], 'max' => [0.8, 0.8, 0.8]]);
        // High above the view, toward the sun: only its shadow falls on the ground in view.
        $dir = self::sunDirection()->normalize();
        $up = $dir->mul(-8.0)->add(new Vec3(0.0, -1.5, 0.0));
        $draws = $this->emitted([$up], $system);

        self::assertSame(1, $system?->stats()['shadowOnly']);
        self::assertGreaterThan(30, self::differingPixels($this->image($renderer, []), $this->image($renderer, $draws)));
    }

    public function testAShadowLodProxyCastsTheShadow(): void
    {
        $renderer = $this->renderer();
        $bounds = ['min' => [-0.8, -0.8, -0.8], 'max' => [0.8, 0.8, 0.8]];
        SkinnedMeshRegistry::register('body', self::skinned(), $bounds);
        SkinnedMeshRegistry::register('body_far', self::skinned(), $bounds);
        SkinnedMeshRegistry::registerLods('body', [[1000.0, 'body_far']]);

        $plain = $this->image($renderer, $this->emitted([new Vec3(0.0, 0.0, 0.0)]));
        $proxied = $this->emitted([new Vec3(0.0, 0.0, 0.0)], shadowLodOffset: 1);

        self::assertCount(2, $proxied);
        self::assertLessThan(10, self::differingPixels($plain, $this->image($renderer, $proxied)), 'same mesh as proxy: same picture');
        $noShadow = $this->image($renderer, [$proxied[0]]);
        self::assertGreaterThan(30, self::differingPixels($plain, $noShadow), 'without the proxy the shadow is gone');
    }

    public function testThePackedUploadDrawsWhatTheArrayUploadDraws(): void
    {
        $skin = self::skinned();
        $packed = PackedSkinnedMeshData::fromSkinnedMeshData($skin);
        SkinnedMeshRegistry::register('body', $skin);
        SkinnedMeshRegistry::registerPacked('bytes', $packed, null, $packed->gpuVertexBytes());
        SkinnedMeshRegistry::registerPacked('lazy', $packed);
        $palette = $skin->palette(self::rig(), Pose::degrees(['arm' => [0, 0, 80]])->raw());
        $renderer = $this->renderer();
        $at = Mat4::identity();

        $arrays = $this->image($renderer, [DrawSkinnedMesh::single('body', 'm', $at, $palette)]);
        $bytes = $this->image($renderer, [DrawSkinnedMesh::single('bytes', 'm', $at, $palette)]);
        $lazy = $this->image($renderer, [DrawSkinnedMesh::single('lazy', 'm', $at, $palette)]);

        self::assertGreaterThan(200, self::differingPixels($this->image($renderer, []), $arrays));
        self::assertNull(SkinnedMeshRegistry::gpuVertices('bytes'), 'the upload released the handed-in bytes');
        self::assertFalse(SkinnedMeshRegistry::hasArrays('bytes'), 'uploading kept no arrays in the registry');
        self::assertFalse(SkinnedMeshRegistry::hasArrays('lazy'));
        self::assertSame(md5($arrays), md5($bytes));
        self::assertSame(md5($arrays), md5($lazy));
    }

    public function testACommandSphereReplacesTheMeshSphere(): void
    {
        $skin = self::skinned();
        SkinnedMeshRegistry::register('body', $skin);
        $palette = $skin->palette(self::rig(), (new Pose())->raw());
        $renderer = $this->renderer();

        $this->image($renderer, [new DrawSkinnedMesh('body', 'm', [Mat4::identity()], [$palette], sphere: [60.0, 0.0, 0.0, 0.5])]);
        self::assertSame(1, $renderer->skinInstancesCulled());
        $this->image($renderer, [new DrawSkinnedMesh('body', 'm', [Mat4::translation(60.0, 0.0, 0.0)], [$palette], sphere: [-60.0, 0.0, 0.0, 0.5])]);
        self::assertSame(0, $renderer->skinInstancesCulled());
    }
}
