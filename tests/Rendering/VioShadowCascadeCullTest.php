<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Quality\ShadowCascades;

/**
 * Per-cascade culling of instanced batches: a batch is drawn into the cascades
 * whose light volume it reaches, the picture does not change, the draw count of
 * the far cascades does. Draw counts are exact and independent of the adapter;
 * the images come from a software adapter and only compare two settings.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioShadowCascadeCullTest extends TestCase
{
    use ShadowRenderHarness;

    public static function setUpBeforeClass(): void
    {
        self::gpuBoot();
    }

    public static function tearDownAfterClass(): void
    {
        self::gpuShutdown();
    }

    private static function batch(string $key, float $x, float $z, float $scaleY = 1.0): DrawMeshInstanced
    {
        $m = Mat4::translation($x, 0.5 * $scaleY, $z)->multiply(Mat4::scaling(1.0, $scaleY, 1.0));

        return DrawMeshInstanced::flat('box', 'orange', $m->toArray(), 1, isStatic: true, staticKey: $key);
    }

    /**
     * A ground the camera sees plus batches at 0, 30, 100 and 600 m: the nearest
     * lies in every cascade, the next in the two larger ones, then the largest only,
     * the last in none.
     *
     * @return list<object>
     */
    private function scene(): array
    {
        return [
            $this->groundDraw(8.0),
            self::batch('near', 0.0, 0.0),
            self::batch('mid', 30.0, 0.0),
            self::batch('far', 100.0, 0.0),
            self::batch('remote', 600.0, 0.0),
        ];
    }

    /** @param list<object> $draws */
    private function frame(\PHPolygon\Rendering\VioRenderer3D $renderer, array $draws, ?Vec3 $sun = null): string
    {
        return $this->renderShadowScene($renderer, $draws, new Vec3(0.0, 5.0, 6.0), $sun);
    }

    public function testBatchesGoOnlyIntoTheCascadesTheyReach(): void
    {
        $renderer = $this->shadowRenderer(new ShadowCascades());
        $this->frame($renderer, $this->scene());

        // The ground (one grouped caster draw) goes everywhere, then near / mid / far by reach.
        self::assertSame(['draws' => [2, 3, 4], 'instances' => [2, 3, 4]], $renderer->shadowCascadeDrawStats());
        $cull = $renderer->instancedBatchCullStats();
        self::assertSame(1, $cull['culledShadow'], 'the 600 m batch reaches no cascade');

        $off = $this->shadowRenderer(new ShadowCascades(perCascadeCulling: false));
        $this->frame($off, $this->scene());
        self::assertSame(['draws' => [4, 4, 4], 'instances' => [4, 4, 4]], $off->shadowCascadeDrawStats(), 'off: one test against the largest cascade, every batch everywhere');
    }

    public function testThePictureDoesNotChange(): void
    {
        // Tall casters just outside the near cascades whose long shadows fall into view.
        $draws = [
            $this->groundDraw(8.0),
            self::batch('t1', -9.0, -2.0, 6.0),
            self::batch('t2', 14.0, 3.0, 8.0),
            self::batch('t3', 2.0, -17.0, 12.0),
            self::batch('t4', 40.0, 0.0, 30.0),
            self::batch('near', 1.0, 0.0),
        ];
        foreach ([new Vec3(0.4, -1.0, 0.3), new Vec3(-1.0, -0.6, 0.1), new Vec3(0.0, -1.0, 0.0)] as $i => $sun) {
            $on = $this->frame($this->shadowRenderer(new ShadowCascades()), $draws, $sun);
            $statsOn = $this->shadowRenderer(new ShadowCascades())->shadowCascadeDrawStats();
            $off = $this->frame($this->shadowRenderer(new ShadowCascades(perCascadeCulling: false)), $draws, $sun);
            self::assertSame(md5($off), md5($on), "sun $i: per-cascade culling draws the same image");
            self::assertNotSame([], $statsOn['draws']);
        }
        // The casters are not decoration: without them the picture is another one.
        $bare = $this->frame($this->shadowRenderer(new ShadowCascades()), [$this->groundDraw(8.0)]);
        self::assertGreaterThan(200, self::imageDiff($bare, $this->frame($this->shadowRenderer(new ShadowCascades()), $draws)));
    }

    public function testMinimumProjectedSizeKeepsSmallPropsOutOfTheFarCascade(): void
    {
        // A unit box spans ~12 texels in the 150 m cascade of a 2048 map; 1024 (Low) halves that to ~6.
        $renderer = $this->shadowRenderer(new ShadowCascades(minCasterTexels: [0.0, 0.0, 100.0]));
        $image = $this->frame($renderer, $this->scene());

        // Every unit box is too small for cascade 2; the ground (a grouped DrawMesh) is not tested.
        self::assertSame(['draws' => [2, 3, 1], 'instances' => [2, 3, 1]], $renderer->shadowCascadeDrawStats());

        $default = $this->frame($this->shadowRenderer(new ShadowCascades()), $this->scene());
        self::assertSame(md5($default), md5($image), 'nothing in view depends on the far cascade');
    }
}
