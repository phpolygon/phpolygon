<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Character\FigurePart;
use PHPolygon\Character\HumanoidDetail;
use PHPolygon\Character\HumanoidGait;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidMotion;
use PHPolygon\Character\HumanoidRig;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Character\PaletteBinding;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\SkinnedMeshRegistry;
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
use PHPolygon\Rendering\SurfacePalette;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Rendering\VioTextureManager;

/**
 * A skinned character figure on the real renderer against the same figure merged without skin: the rest pose with
 * the surface palette material (does the skinned program read the palette maps?), and a walking pose against the
 * CPU-posed mesh. Hardware run: PHPOLYGON_TEST_VIO_BACKEND=d3d12 PHPOLYGON_TEST_VIO_HARDWARE=1.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioSkinnedFigureTest extends TestCase
{
    private const SIZE = 192;

    private const array MATERIALS = [
        FigurePart::CHEST => 'f_shirt', FigurePart::SHIRT => 'f_shirt', FigurePart::PANTS => 'f_pants',
        FigurePart::SKIN => 'f_skin', FigurePart::HAIR => 'f_hair', FigurePart::SHOE => 'f_shoe',
        FigurePart::EYE_WHITE => 'f_eye', FigurePart::PUPIL => 'f_pupil', FigurePart::GLINT => 'f_glint',
        FigurePart::MOUTH => 'f_mouth',
    ];

    private ?\VioContext $ctx = null;
    private VioRenderer3D $renderer;
    private VioTextureManager $textures;

    protected function setUp(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
        SkinnedMeshRegistry::clear();
        ProcModeShaderRegistry::clear();
    }

    protected function tearDown(): void
    {
        unset($this->renderer, $this->textures);
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
        MaterialRegistry::clear();
        MeshRegistry::clear();
        SkinnedMeshRegistry::clear();
        ProcModeShaderRegistry::clear();
    }

    private function start(ShadowQuality $shadows, ScreenSpaceAO $ao = ScreenSpaceAO::Off): void
    {
        $this->ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_model' => 6, 'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($this->ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->textures = new VioTextureManager($this->ctx);
        $this->renderer = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
        $this->renderer->setTextureManager($this->textures);
        $this->renderer->applySettings(new GraphicsSettings(shadowQuality: $shadows, antiAliasing: AntiAliasing::Off, bloom: false, ambientOcclusion: $ao));
        if (!$this->renderer->skinningAvailable()) {
            $this->markTestSkipped('no vertex storage buffers on this backend');
        }
        if (ProcModeShaderRegistry::samplerRegisters() < ProcModeShaderRegistry::SAMPLER_REGISTERS_2_40) {
            $this->markTestSkipped('no material maps with this php-vio');
        }
    }

    /** The low-detail kit (the hand takes seconds to build at full detail), a palette over all roles. */
    private function figure(): array
    {
        $i = 0;
        foreach (array_unique(array_values(self::MATERIALS)) as $id) {
            MaterialRegistry::register($id, new Material(albedo: new Color(0.15 + 0.09 * $i, 0.55 - 0.04 * $i, 0.2 + 0.06 * $i), roughness: 0.25 + 0.08 * $i, metallic: $i === 3 ? 1.0 : 0.0, useEnvironmentMap: false));
            $i++;
        }
        $palette = SurfacePalette::fromMaterials(array_values(array_unique(array_values(self::MATERIALS))));
        $palette->install($this->textures, 'f_palette');
        $spec = (new HumanoidSpec())->asNaked()->withDetail(HumanoidDetail::low());
        $layout = new HumanoidLayout(new HumanoidKit($spec));
        $binding = new PaletteBinding($palette, 'f_palette', true);

        return [$spec, $layout, $binding];
    }

    /** @param list<object> $draws */
    private function image(array $draws): string
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 1.0, 3.6), new Vec3(0.0, 0.9, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(40.0), 1.0, 0.1, 30.0),
        ));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.25));
        $list->add(new SetDirectionalLight(new Vec3(-0.35, -0.5, -0.8), new Color(1.0, 1.0, 1.0), 1.6));
        foreach ($draws as $d) {
            $list->add($d);
        }

        return $this->renderer->renderToImage($list, self::SIZE, self::SIZE, new Color(0.02, 0.02, 0.03));
    }

    /** @return array{0: int, 1: int} max byte difference, pixels that differ by more than 8 */
    private static function compare(string $a, string $b): array
    {
        $max = 0;
        $over = 0;
        for ($i = 0, $n = strlen($a); $i < $n; $i += 4) {
            $d = max(abs(ord($a[$i]) - ord($b[$i])), abs(ord($a[$i + 1]) - ord($b[$i + 1])), abs(ord($a[$i + 2]) - ord($b[$i + 2])));
            $max = max($max, $d);
            if ($d > 8) {
                $over++;
            }
        }

        return [$max, $over];
    }

    private static function covered(string $a, string $empty): int
    {
        return self::compare($a, $empty)[1];
    }

    /** @return array<string, array{0: ScreenSpaceAO}> */
    public static function pathProvider(): array
    {
        return ['forward' => [ScreenSpaceAO::Off], 'G-buffer with SSAO' => [ScreenSpaceAO::Medium]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pathProvider')]
    public function testTheSkinnedRestPoseDrawsLikeTheUnskinnedPaletteMesh(ScreenSpaceAO $ao): void
    {
        $this->start(ShadowQuality::Off, $ao);
        [$spec, $layout, $binding] = $this->figure();
        $plain = $layout->merged(self::MATERIALS, palette: $binding)->register();
        $skinned = $layout->merged(self::MATERIALS, palette: $binding, skinned: true)->register();
        $rig = HumanoidRig::forSpec($spec);
        $skin = $skinned->skin();
        self::assertNotNull($skin);
        $mesh = SkinnedMeshRegistry::get($skinned->groups[0]->meshId);
        self::assertNotNull($mesh);
        $bind = $mesh->palette($rig, [[], null]);

        $empty = $this->image([]);
        $reference = $this->image([new DrawMesh($plain->groups[0]->meshId, 'f_palette', Mat4::identity())]);
        $candidate = $this->image([DrawSkinnedMesh::single($skinned->groups[0]->meshId, 'f_palette', Mat4::identity(), $bind)]);
        [$max, $over] = self::compare($reference, $candidate);
        fprintf(STDERR, "[skinned figure] rest pose, palette material, AO %s: max byte difference %d, %d pixels over 8 (figure covers %d)\n", $ao->value, $max, $over, self::covered($reference, $empty));
        self::assertGreaterThan(2000, self::covered($reference, $empty), 'the figure is on the image');
        self::assertSame(0, $over, 'the skinned program shades the palette material like the plain one');
        self::assertLessThanOrEqual(8, $max);
    }

    public function testAWalkingSkinnedFigureDrawsLikeTheCpuPosedMesh(): void
    {
        $this->start(ShadowQuality::Off);
        [$spec, $layout, $binding] = $this->figure();
        $skinned = $layout->merged(self::MATERIALS, palette: $binding, skinned: true)->register();
        $rig = HumanoidRig::forSpec($spec);
        $skin = $skinned->skin();
        self::assertNotNull($skin);
        $data = SkinnedMeshRegistry::get($skinned->groups[0]->meshId);
        self::assertNotNull($data);
        $pose = HumanoidMotion::walkPose($spec, $rig, new HumanoidGait($spec, true), 1.9);
        $palette = $data->palette($rig, $pose->raw());
        MeshRegistry::register('f_cpu', $data->skin($palette));

        $empty = $this->image([]);
        $rest = $this->image([DrawSkinnedMesh::single($skinned->groups[0]->meshId, 'f_palette', Mat4::identity(), $data->palette($rig, [[], null]))]);
        $cpu = $this->image([new DrawMesh('f_cpu', 'f_palette', Mat4::identity())]);
        $gpu = $this->image([DrawSkinnedMesh::single($skinned->groups[0]->meshId, 'f_palette', Mat4::identity(), $palette)]);
        [$max, $over] = self::compare($cpu, $gpu);
        [, $moved] = self::compare($rest, $gpu);
        fprintf(STDERR, "[skinned figure] walking pose against the CPU-posed mesh: max byte difference %d, %d pixels over 8; the pose moved %d pixels from rest (figure covers %d)\n", $max, $over, $moved, self::covered($cpu, $empty));
        self::assertGreaterThan(300, $moved, 'the walk changes the picture');
        self::assertLessThan(60, $over, 'GPU skinning matches the CPU reference');
    }

    public function testTheSkinnedFigureCastsItsShadow(): void
    {
        $this->start(ShadowQuality::Medium);
        [$spec, $layout, $binding] = $this->figure();
        $plain = $layout->merged(self::MATERIALS, palette: $binding)->register();
        $skinned = $layout->merged(self::MATERIALS, palette: $binding, skinned: true)->register();
        $data = SkinnedMeshRegistry::get($skinned->groups[0]->meshId);
        self::assertNotNull($data);
        MeshRegistry::register('f_floor', \PHPolygon\Geometry\BoxMesh::generate(6.0, 0.1, 6.0));
        MaterialRegistry::register('f_floor', new Material(albedo: new Color(0.6, 0.6, 0.6), roughness: 1.0, useEnvironmentMap: false));
        $floor = new DrawMesh('f_floor', 'f_floor', Mat4::translation(0.0, -0.05, 0.0));
        $bind = $data->palette(HumanoidRig::forSpec($spec), [[], null]);

        $reference = $this->image([$floor, new DrawMesh($plain->groups[0]->meshId, 'f_palette', Mat4::identity())]);
        $candidate = $this->image([$floor, DrawSkinnedMesh::single($skinned->groups[0]->meshId, 'f_palette', Mat4::identity(), $bind)]);
        [$max, $over] = self::compare($reference, $candidate);
        fprintf(STDERR, "[skinned figure] rest pose with shadows on a floor: max byte difference %d, %d pixels over 8\n", $max, $over);
        self::assertLessThan(60, $over, 'body and shadow match the unskinned figure');
    }
}
