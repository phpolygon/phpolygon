<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Quality\ShadowCascades;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * Cached static shadow maps (ShadowCascades::$staticCache): casters flagged
 * shadowStatic are rendered into a depth map per cascade once, the cascade starts
 * each frame as a copy of it and only the other casters are drawn on top. The cache
 * is rendered again when the static set changes, when the camera leaves the
 * cascade's snap cell or when the sun turns past the configured angle. Images come
 * from a software adapter and are compared between two settings only.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioShadowStaticCacheTest extends TestCase
{
    use ShadowRenderHarness;

    private const array SUN = [0.3, -1.0, 0.2];

    public static function setUpBeforeClass(): void
    {
        self::gpuBoot();
    }

    public static function tearDownAfterClass(): void
    {
        self::gpuShutdown();
    }

    private function cached(int $stagger = 0): ShadowCascades
    {
        return new ShadowCascades(staticCache: true, staticCacheAngle: 1.0, staticCacheCell: [4.0, 12.0, 40.0], staticCacheStagger: $stagger);
    }

    /**
     * The scene's static casters.
     *
     * @return list<object>
     */
    private function staticSet(string $prefix = 's'): array
    {
        $tower = Mat4::translation(-2.0, 1.5, -1.0)->multiply(Mat4::scaling(1.0, 3.0, 1.0));
        $wall = Mat4::translation(3.0, 1.0, -2.0)->multiply(Mat4::scaling(0.5, 2.0, 3.0));

        return [
            new DrawMesh('box', 'ground', Mat4::translation(0.0, -1.0, 0.0)->multiply(Mat4::scaling(8.0, 0.2, 8.0)), shadowStatic: true),
            new DrawMesh('box', 'orange', $tower, shadowStatic: true),
            DrawMeshInstanced::flat('box', 'orange', $wall->toArray(), 1, isStatic: true, staticKey: $prefix . 'wall', shadowStatic: true),
        ];
    }

    private function mover(float $x): DrawMesh
    {
        return new DrawMesh('box', 'orange', Mat4::translation($x, 0.5, 1.5));
    }

    /** @param list<object> $draws */
    private function frame(VioRenderer3D $renderer, array $draws, float $eyeX = 0.0, ?Vec3 $sun = null): string
    {
        return $this->renderShadowScene($renderer, $draws, new Vec3($eyeX, 5.0, 6.0), $sun ?? new Vec3(...self::SUN), new Vec3($eyeX, 0.0, 0.0));
    }

    public function testCachedShadowsMatchUncachedOnes(): void
    {
        $static = $this->staticSet();
        $draws = [...$static, $this->mover(-0.5)];

        $off = $this->shadowRenderer(new ShadowCascades());
        $reference = $this->frame($off, $draws);
        $bare = $this->frame($off, [$static[0]]);
        $statsOff = $off->staticShadowCacheStats();

        $on = $this->shadowRenderer($this->cached());
        $on->invalidateStaticShadows();
        $cachedImage = $this->frame($on, $draws);

        self::assertFalse($statsOff['active'], 'the cache is off by default');
        self::assertSame(['active' => true, 'rendered' => [true, true, true]], $on->staticShadowCacheStats());
        self::assertSameShadows($bare, $reference, $cachedImage, 'cached and uncached shadows');

        // A second frame is served from the cache and looks the same.
        $second = $this->frame($on, $draws);
        self::assertSame(['active' => true, 'rendered' => [false, false, false]], $on->staticShadowCacheStats());
        self::assertSame(md5($cachedImage), md5($second));
    }

    public function testCacheLeavesNothingOutWhenEveryCasterIsStatic(): void
    {
        // Nothing dynamic: the whole shadow comes from the copy. A broken copy would leave the ground lit.
        $static = $this->staticSet('all');
        $reference = $this->frame($this->shadowRenderer(new ShadowCascades()), $static);
        $bare = $this->frame($this->shadowRenderer(new ShadowCascades()), [$static[0]]);

        $on = $this->shadowRenderer($this->cached());
        $on->invalidateStaticShadows();
        $cachedImage = $this->frame($on, $static);

        self::assertGreaterThan(300, self::differingPixels($bare, $cachedImage), 'the copied shadow is on the ground');
        self::assertSameShadows($bare, $reference, $cachedImage, 'all-static scene');
    }

    public function testDynamicCastersDrawOnTopOfTheCopy(): void
    {
        $static = $this->staticSet('dyn');
        $on = $this->shadowRenderer($this->cached());
        $on->invalidateStaticShadows();
        $left = $this->frame($on, [...$static, $this->mover(-3.0)]);
        $right = $this->frame($on, [...$static, $this->mover(3.5)]);
        self::assertSame(['active' => true, 'rendered' => [false, false, false]], $on->staticShadowCacheStats(), 'the mover is not part of the cache');

        $off = $this->shadowRenderer(new ShadowCascades());
        $refLeft = $this->frame($off, [...$static, $this->mover(-3.0)]);
        $refRight = $this->frame($off, [...$static, $this->mover(3.5)]);

        $bare = $this->frame($off, [$static[0]]);
        self::assertGreaterThan(300, self::differingPixels($left, $right), 'the dynamic shadow (and the box casting it) moves');
        self::assertSameShadows($bare, $refLeft, $left, 'mover on the left');
        self::assertSameShadows($bare, $refRight, $right, 'mover on the right');
    }

    public function testCacheIsRenderedAgainWhenItsInputsChange(): void
    {
        $static = $this->staticSet('inv');
        $on = $this->shadowRenderer($this->cached());
        $on->invalidateStaticShadows();
        $rendered = fn (): array => $on->staticShadowCacheStats()['rendered'];

        $this->frame($on, $static);
        self::assertSame([true, true, true], $rendered(), 'first frame fills every cascade');
        $this->frame($on, $static, 1.0);
        self::assertSame([false, false, false], $rendered(), 'camera moved inside every snap cell (4 / 12 / 40 m)');
        $this->frame($on, $static, 3.0);
        self::assertSame([true, false, false], $rendered(), 'left the 4 m cell of the nearest cascade only');
        $this->frame($on, $static, 3.0, new Vec3(0.3, -1.0, 0.2 + 0.004));
        self::assertSame([false, false, false], $rendered(), 'the sun turned less than a degree');
        $this->frame($on, $static, 3.0, new Vec3(0.6, -1.0, 0.2));
        self::assertSame([true, true, true], $rendered(), 'the sun turned past the angle');

        $this->frame($on, [...$static, new DrawMesh('box', 'orange', Mat4::translation(1.0, 0.5, -3.0), shadowStatic: true)], 3.0, new Vec3(0.6, -1.0, 0.2));
        self::assertSame([true, true, true], $rendered(), 'a new static caster');
        $this->frame($on, [...$static, new DrawMesh('box', 'orange', Mat4::translation(1.0, 0.5, -3.0), shadowStatic: true)], 3.0, new Vec3(0.6, -1.0, 0.2));
        self::assertSame([true, true, true], $rendered(), 'a static caster with a new Mat4 object counts as a change');

        $same = [...$static];
        $this->frame($on, $same, 3.0, new Vec3(0.6, -1.0, 0.2));
        $this->frame($on, $same, 3.0, new Vec3(0.6, -1.0, 0.2));
        self::assertSame([false, false, false], $rendered());
        $on->invalidateStaticShadows();
        $this->frame($on, $same, 3.0, new Vec3(0.6, -1.0, 0.2));
        self::assertSame([true, true, true], $rendered(), 'invalidateStaticShadows()');
    }

    public function testStaggerSpreadsTheRebuildOverFrames(): void
    {
        $static = $this->staticSet('stg');
        // A renderer of its own: its first frame has no cache at all.
        $on = $this->freshRenderer($this->cached(stagger: 1));
        $counts = [];
        for ($i = 0; $i < 4; $i++) {
            $image = $this->frame($on, $static);
            $counts[] = count(array_filter($on->staticShadowCacheStats()['rendered']));
        }
        // The first frame has to fill every cascade (nothing to show otherwise); after that nothing is left to do.
        self::assertSame([3, 0, 0, 0], $counts);

        // A changed static set is then taken up one cascade per frame.
        $changed = [...$static, new DrawMesh('box', 'orange', Mat4::translation(1.0, 0.5, -3.0), shadowStatic: true)];
        $counts = [];
        for ($i = 0; $i < 4; $i++) {
            $this->frame($on, $changed);
            $counts[] = count(array_filter($on->staticShadowCacheStats()['rendered']));
        }
        self::assertSame([1, 1, 1, 0], $counts);
        self::assertNotSame('', $image);
    }

    public function testFlagsAreIgnoredWithTheCacheOff(): void
    {
        $static = $this->staticSet('off');
        $plain = [
            new DrawMesh('box', 'ground', Mat4::translation(0.0, -1.0, 0.0)->multiply(Mat4::scaling(8.0, 0.2, 8.0))),
            ...array_slice($static, 1),
        ];
        $off = $this->shadowRenderer(new ShadowCascades());
        self::assertSame(md5($this->frame($off, $plain)), md5($this->frame($off, $static)), 'shadowStatic changes nothing while the cache is off');
    }
}
