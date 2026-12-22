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
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\System\PosePlayerSystem;
use PHPolygon\System\SkinnedMeshRendererSystem;
use PHPolygon\System\Transform3DSystem;

/**
 * The warm-up covers the GPU skinning programs: with skinned meshes registered, the first frame that draws a
 * figure finds `default_skin`, `default_skin_mrt`, `shadow_skin` (and their grid-less / motion twins) compiled
 * already instead of building them inside the frame. Which adapter ran is the machine's.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioSkinnedWarmTest extends TestCase
{
    private const SIZE = 64;

    private ?\VioContext $ctx = null;

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_model' => 6, 'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        $this->clearRegistries();
        $rig = self::rig();
        PoseLibrary::registerRig('two', $rig);
        PoseLibrary::registerClip('bent', PoseClip::keyframes([[0.0, Pose::degrees(['arm' => [0, 0, 80]])]]));
        MaterialRegistry::register('m', new Material(albedo: new Color(0.8, 0.5, 0.3), useEnvironmentMap: false));
        MaterialRegistry::register('g', new Material(albedo: new Color(0.9, 0.9, 0.9), useEnvironmentMap: false));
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

    private static function registerFigure(): void
    {
        $mesh = SphereMesh::generate(0.5, 12, 16);
        $influences = [];
        for ($i = 0; $i < $mesh->vertexCount(); $i++) {
            $w = max(0.0, min(1.0, ($mesh->vertices[$i * 3 + 1] + 0.2) / 0.4));
            $influences[] = $w <= 0.0 ? ['root' => 1.0] : ($w >= 1.0 ? ['arm' => 1.0] : ['root' => 1.0 - $w, 'arm' => $w]);
        }
        SkinnedMeshRegistry::register('body', SkinnedMeshData::fromInfluences($mesh, $influences, self::rig()), ['min' => [-0.8, -0.8, -0.8], 'max' => [0.8, 0.8, 0.8]]);
    }

    private function renderer(AntiAliasing $aa = AntiAliasing::Off): VioRenderer3D
    {
        self::assertNotNull($this->ctx);
        $r = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
        $r->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::Medium, antiAliasing: $aa, bloom: false));
        if (!$r->skinningAvailable()) {
            $this->markTestSkipped('no vertex storage buffers on this backend');
        }

        return $r;
    }

    /** @return list<DrawSkinnedMesh> */
    private static function figureDraws(): array
    {
        $world = new World();
        $list = new RenderCommandList();
        $world->addSystem(new PosePlayerSystem());
        $world->addSystem(new Transform3DSystem());
        $world->addSystem(new SkinnedMeshRendererSystem($list));
        $world->createEntity()->attach(new DirectionalLight(direction: new Vec3(0.3, -1.0, -0.2), color: new Color(1.0, 1.0, 1.0), intensity: 2.0));
        $e = $world->createEntity();
        $e->attach(new Transform3D(position: new Vec3(0.0, 0.0, 0.0)));
        $e->attach(new SkinnedMeshRenderer('body', 'm'));
        $e->attach(new PosePlayer('two', [], 'bent'));
        $world->update(0.0);
        $list->add(new SetCamera(Mat4::identity(), Mat4::identity()));
        $world->render();

        return array_values(array_filter($list->getCommands(), static fn($c) => $c instanceof DrawSkinnedMesh));
    }

    private function frame(VioRenderer3D $r): void
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 2.0, 6.0), new Vec3(0.0, -0.3, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(0.8, 1.0, 0.1, 50.0),
        ));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.3));
        $list->add(new SetDirectionalLight(new Vec3(0.3, -1.0, -0.2), new Color(1.0, 1.0, 1.0), 2.0));
        $list->add(new DrawMesh('ground', 'g', Mat4::translation(0.0, -1.5, 0.0)));
        $draws = self::figureDraws();
        self::assertNotSame([], $draws, 'the figure emits a skinned draw');
        foreach ($draws as $d) {
            $list->add($d);
        }
        $r->renderToImage($list, self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
    }

    /** @return list<string> */
    private static function compiled(VioRenderer3D $r): array
    {
        return array_column($r->shaderCompileTimings(), 0);
    }

    public function testTheFirstFigureFrameFindsEverySkinProgramCompiled(): void
    {
        self::registerFigure();
        $r = $this->renderer();
        foreach ($r->warmMaterialPrograms() as $_) {
        }
        $warm = self::compiled($r);
        foreach (['default_skin', 'default_skin_mrt', 'shadow_skin'] as $id) {
            self::assertContains($id, $warm, "$id is built by the warm-up");
        }

        $this->frame($r);
        self::assertSame($warm, self::compiled($r), 'the first frame with a figure compiles no program');
        self::assertSame([], iterator_to_array($r->warmMaterialPrograms(), false), 'and nothing is left to warm');
    }

    public function testTheCutOutShadowProgramIsWarmAndTheFirstHairFrameBuildsNothing(): void
    {
        self::registerFigure();
        $r = $this->renderer();
        // A hair card: alpha-cut albedo texture on a skinned caster, which the shadow pass draws with shadow_skin_cutout.
        $tex = vio_texture($this->ctx, ['data' => "\xFF\xFF\xFF\x00\xFF\xFF\xFF\xFF", 'width' => 2, 'height' => 1, 'filter' => VIO_FILTER_NEAREST]);
        self::assertNotFalse($tex);
        $r->registerGpuTexture('half', $tex);
        MaterialRegistry::register('cut', new Material(albedo: new Color(0.2, 0.8, 0.2), useEnvironmentMap: false, albedoTexture: 'half', alphaCutoff: 0.5, twoSided: true));

        foreach ($r->warmMaterialPrograms() as $_) {
        }
        $warm = self::compiled($r);
        self::assertContains('shadow_skin_cutout', $warm, 'the cut-out shadow program is built by the warm-up');

        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 2.0, 6.0), new Vec3(0.0, -0.3, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(0.8, 1.0, 0.1, 50.0),
        ));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.3));
        $list->add(new SetDirectionalLight(new Vec3(0.3, -1.0, -0.2), new Color(1.0, 1.0, 1.0), 2.0));
        $list->add(new DrawMesh('ground', 'g', Mat4::translation(0.0, -1.5, 0.0)));
        foreach (self::figureDraws() as $d) {
            $list->add(new DrawSkinnedMesh($d->meshId, 'cut', $d->models, $d->palettes));
        }
        $r->renderToImage($list, self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
        // The colour programs of a cut-out material (`default_skin@...+cutout`) are not part of this warm-up;
        // the shadow program of the caster is.
        self::assertSame([], array_values(array_filter(
            array_diff(self::compiled($r), $warm),
            static fn(string $id): bool => str_starts_with($id, 'shadow'),
        )), 'the first frame with a cut-out caster compiles no shadow program');
        self::assertSame(1, count(array_keys(self::compiled($r), 'shadow_skin_cutout', true)), 'built once');
    }

    public function testTheTemporalMotionTwinIsWarmToo(): void
    {
        self::registerFigure();
        $r = $this->renderer(AntiAliasing::Taa);
        $r->warmShaders();
        // renderToImage() never runs the temporal path, so build the motion program as its first frame does:
        // the skin twin is planned from it.
        $ensure = new \ReflectionMethod($r, 'ensureMotionShaders');
        if ($ensure->invoke($r) !== true) {
            $this->markTestSkipped('no motion-vector programs on this backend');
        }
        foreach ($r->warmMaterialPrograms() as $_) {
        }
        self::assertContains('default_skin_mrt_mv', self::compiled($r));

        $warm = self::compiled($r);
        $this->frame($r);
        self::assertSame($warm, self::compiled($r));
    }

    public function testWithoutSkinnedMeshesTheWarmUpLeavesTheSkinProgramsOut(): void
    {
        $r = $this->renderer();
        foreach ($r->warmMaterialPrograms() as $_) {
        }
        foreach (self::compiled($r) as $id) {
            self::assertStringNotContainsString('_skin', $id, 'a game without figures pays no compile for them');
        }
    }

    public function testAGameThatRegistersFiguresLaterCanAskForTheWarm(): void
    {
        $r = $this->renderer();
        $r->setWarmSkinnedPrograms(true);
        foreach ($r->warmMaterialPrograms() as $_) {
        }
        self::assertContains('default_skin', self::compiled($r));

        self::registerFigure();
        $warm = self::compiled($r);
        $this->frame($r);
        self::assertSame($warm, self::compiled($r));
    }
}
