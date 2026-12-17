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
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetShaderParameter;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\ProcModeRegistry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\Water\WaterShading;
use PHPolygon\Terrain\CoastField;
use PHPolygon\Terrain\CoastTexture;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Rendering\VioTextureManager;

/**
 * waterShoreFoam(): the shoreward bands carry their grain and break-up with them. A straight shore (land west of
 * x = 0, so the distance is x), bands of 4 m running shoreward at 2.5 m/s: after 2 s everything has moved 5 m
 * toward the land, so the image at t = 2 s equals the image at t = 0 shifted by 5 m (8 pixels of 0.625 m).
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioShoreFoamTest extends TestCase
{
    private const SIZE = 64;
    private const HALF = 20.0;

    private ?\VioContext $ctx = null;

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        MeshRegistry::clear();
        MaterialRegistry::clear();
        ProcModeRegistry::clear();
        ProcModeShaderRegistry::clear();
        MeshRegistry::register('sea', BoxMesh::generate(2.0 * self::HALF, 0.1, 2.0 * self::HALF));
        MaterialRegistry::register('sea', new Material(albedo: new Color(1.0, 1.0, 1.0)));
        ProcModeRegistry::map('sea', 2);
        WaterShading::register();
        ProcModeShaderRegistry::declareUniform('u_test_time', 'float');
        ProcModeShaderRegistry::declareUniform('u_test_look', 'vec4');
        ProcModeShaderRegistry::declareUniform('u_test_tune', 'vec4');
        ProcModeShaderRegistry::registerGlsl(
            2,
            '',
            "    if (u_proc_mode == 2) {\n"
            . "        vec3 c = waterCoast(v_worldPos.xz);\n"
            . "        float f = waterShoreFoamTuned(v_worldPos.xz, c.x, u_test_time, u_test_look, u_test_tune);\n"
            . "        frag_color = outputColor(vec3(f), 1.0);\n"
            . "        return;\n"
            . "    } else",
        );
    }

    protected function tearDown(): void
    {
        ProcModeRegistry::clear();
        ProcModeShaderRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::clear();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    private ?VioRenderer3D $renderer = null;
    private ?CoastTexture $coast = null;

    /** @param list<float> $look @param list<float> $tune */
    private function shot(float $t, array $look = [1.5, 4.0, 2.5, 18.0], array $tune = [7.0, 1.0, 1.0, 1.0]): string
    {
        self::assertNotNull($this->ctx);
        $h = self::HALF;
        if ($this->renderer === null) {
            $this->renderer = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
            $this->renderer->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::Off, antiAliasing: AntiAliasing::Off, ambientOcclusion: ScreenSpaceAO::Off, bloom: false));
            $field = CoastField::waterline(static fn (float $x, float $z): float => $x < 0.0 ? 1.0 : -1.0, 0.0, -$h, $h, -$h, $h, 0.5);
            $this->coast = (new CoastTexture(-$h, -$h, $h, $h, 80, 80, 16.0, 16.0, 16.0))->addField($field)->bake(static fn (float $x, float $z): float => 10.0);
            $textures = new VioTextureManager($this->ctx);
            self::assertNotNull($textures->loadRgba('coast', $this->coast->width, $this->coast->height, $this->coast->rgba()));
            $this->renderer->setTextureManager($textures);
        }
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 30.0, 0.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 0.0, -1.0)),
            Mat4::orthographic(-$h, $h, -$h, $h, 1.0, 100.0),
        ));
        foreach (WaterShading::coastCommands($this->coast, 'coast') as $command) {
            $list->add($command);
        }
        $list->add(new SetShaderParameter('u_test_time', $t));
        $list->add(new SetShaderParameter('u_test_look', $look));
        $list->add(new SetShaderParameter('u_test_tune', $tune));
        $list->add(new DrawMesh('sea', 'sea', Mat4::identity()));

        return $this->renderer->renderToImage($list, self::SIZE, self::SIZE);
    }

    /** Mean absolute red difference of a window: $a at column x + $shift against $b at column x. */
    private static function difference(string $a, string $b, int $x0, int $x1, int $shift = 0): float
    {
        $sum = 0.0;
        $n = 0;
        for ($y = 8; $y < 56; $y++) {
            for ($x = $x0; $x < $x1; $x++) {
                $sum += abs(ord($b[($y * self::SIZE + $x) * 4]) - ord($a[($y * self::SIZE + $x + $shift) * 4]));
                $n++;
            }
        }

        return $sum / $n;
    }

    public function testTheFoamMovesWithItsBands(): void
    {
        $a = $this->shot(0.0);
        $b = $this->shot(2.0);
        // Columns 40 .. 47 (x = 5 .. 9 m from the shore), away from the edge line.
        $moved = self::difference($a, $b, 40, 48, 8);
        $still = self::difference($a, $b, 40, 48);
        fprintf(STDERR, "[shore foam] mean |image(t=2) - image(t=0) shifted 5 m|: %.2f, unshifted: %.2f\n", $moved, $still);
        self::assertGreaterThan(5.0, $still, 'the test window holds foam');
        self::assertLessThan($still * 0.25, $moved, 'the foam of t = 2 s is that of t = 0 moved 5 m shoreward');
    }

    public function testTheBandSpeedMovesTheGrainByTheDistanceTravelled(): void
    {
        // 5 m/s for 1 s and 2.5 m/s for 2 s run the same 5 m: the same image where the edge line does not reach.
        $fast = $this->shot(1.0, [1.5, 4.0, 5.0, 18.0]);
        $slow = $this->shot(2.0, [1.5, 4.0, 2.5, 18.0]);
        $other = $this->shot(1.0, [1.5, 4.0, 2.5, 18.0]);
        $same = self::difference($fast, $slow, 40, 48);
        $differs = self::difference($other, $slow, 40, 48);
        fprintf(STDERR, "[shore foam] same distance %.2f, other distance %.2f\n", $same, $differs);
        self::assertGreaterThan(5.0, $differs);
        self::assertLessThan($differs * 0.1, $same);
    }

    public function testThePulsePeriodSetsTheSwash(): void
    {
        // Bands standing still (speed 0), the edge line x = 0 .. 1.5 m: columns 32 .. 34. At half a period the swash is the same whatever the period is.
        $short = $this->shot(3.5, [1.5, 4.0, 0.0, 18.0], [7.0, 1.0, 1.0, 1.0]);
        $long = $this->shot(7.0, [1.5, 4.0, 0.0, 18.0], [14.0, 1.0, 1.0, 1.0]);
        $wrong = $this->shot(3.5, [1.5, 4.0, 0.0, 18.0], [14.0, 1.0, 1.0, 1.0]);
        $same = self::difference($short, $long, 32, 35);
        $differs = self::difference($short, $wrong, 32, 35);
        fprintf(STDERR, "[shore foam] swash same phase %.2f, other phase %.2f\n", $same, $differs);
        self::assertGreaterThan(3.0, $differs);
        self::assertLessThan($differs * 0.1, $same);
    }

    public function testTheEdgeStrengthAndTheGrainScaleAreTunable(): void
    {
        $normal = $this->shot(1.0);
        $noLine = $this->shot(1.0, tune: [7.0, 1.0, 1.0, 0.0]);
        $fine = $this->shot(1.0, tune: [7.0, 2.0, 1.0, 1.0]);
        self::assertGreaterThan(2.0, self::difference($normal, $noLine, 32, 35), 'strength 0 takes the edge line away');
        self::assertGreaterThan(2.0, self::difference($normal, $fine, 36, 56), 'a finer grain changes the bands');
        self::assertSame($normal, $this->shot(1.0, tune: [7.0, 1.0, 1.0, 1.0]), 'the same settings give the same image');
    }
}
