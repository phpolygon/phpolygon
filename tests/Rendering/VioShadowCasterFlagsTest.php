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
 * Caster flags on draw commands: DrawMeshInstanced::$shadowOnly (a proxy only the
 * shadow passes see), $shadowMaxDistance and $shadowClass on DrawMesh and
 * DrawMeshInstanced ("cast only within X metres" without a second command).
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioShadowCasterFlagsTest extends TestCase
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

    /** @param list<object> $draws */
    private function frame(VioRenderer3D $renderer, array $draws, ?Vec3 $eye = null): string
    {
        // The sun stands high: the shadow of the box at the origin falls onto the visible ground.
        return $this->renderShadowScene($renderer, $draws, $eye ?? new Vec3(0.0, 5.0, 6.0), new Vec3(0.3, -1.0, 0.2));
    }

    private static function box(string $key, float $x = 0.0, bool $shadowOnly = false, float $maxDistance = 0.0, int $class = 0): DrawMeshInstanced
    {
        $m = Mat4::translation($x, 1.5, 0.0)->multiply(Mat4::scaling(1.0, 3.0, 1.0));

        return DrawMeshInstanced::flat('box', 'orange', $m->toArray(), 1, isStatic: true, staticKey: $key, shadowOnly: $shadowOnly, shadowMaxDistance: $maxDistance, shadowClass: $class);
    }

    private static function orangePixels(string $image): int
    {
        $n = 0;
        for ($i = 0; $i < strlen($image); $i += 4) {
            // Lit orange (0.9, 0.4, 0.15) comes out around 182,126,67; the grey ground has r = b.
            if (ord($image[$i]) - ord($image[$i + 2]) > 50) {
                $n++;
            }
        }

        return $n;
    }

    public function testShadowOnlyProxyCastsAShadowAndIsNeverDrawn(): void
    {
        $renderer = $this->shadowRenderer();
        $ground = [$this->groundDraw(8.0)];
        $bare = $this->frame($renderer, $ground);
        $proxy = $this->frame($renderer, [...$ground, self::box('p', shadowOnly: true)]);
        $visible = $this->frame($renderer, [...$ground, self::box('v')]);

        self::assertSame(0, self::orangePixels($bare));
        self::assertSame(0, self::orangePixels($proxy), 'the proxy itself is not drawn');
        self::assertGreaterThan(20, self::orangePixels($visible), 'the same batch without the flag is');
        self::assertGreaterThan(300, self::imageDiff($bare, $proxy), 'but its shadow is on the ground');
    }

    public function testShadowOnlyProxyStaysOutOfTheCameraPassesCounters(): void
    {
        $renderer = $this->shadowRenderer();
        $this->frame($renderer, [$this->groundDraw(8.0), self::box('p', shadowOnly: true)]);
        // One batch left the camera's passes before the view test; it still reached the shadow map.
        self::assertSame(['draws' => [2, 2, 2], 'instances' => [2, 2, 2]], $renderer->shadowCascadeDrawStats());
        self::assertSame(0, $renderer->instancedBatchCullStats()['batches'], 'the view test never saw it');
    }

    public function testInstancedShadowMaxDistance(): void
    {
        $renderer = $this->shadowRenderer();
        $ground = [$this->groundDraw(8.0)];
        $bare = $this->frame($renderer, $ground);

        // ~7 m from the camera: a 20 m limit keeps the shadow, a 1 m limit drops the batch.
        $far = $this->frame($renderer, [...$ground, self::box('a', maxDistance: 20.0)]);
        self::assertSame(['draws' => [2, 2, 2], 'instances' => [2, 2, 2]], $renderer->shadowCascadeDrawStats());
        $near = $this->frame($renderer, [...$ground, self::box('b', maxDistance: 1.0)]);
        self::assertSame(['draws' => [1, 1, 1], 'instances' => [1, 1, 1]], $renderer->shadowCascadeDrawStats());

        self::assertGreaterThan(300, self::imageDiff($bare, $far));
        self::assertSame(0, self::orangePixels($near) - self::orangePixels($far), 'both draw the box itself');
        // Without its shadow the dropped batch's picture is the unshadowed one plus the box.
        $noShadow = $this->frame($renderer, [...$ground, DrawMeshInstanced::flat('box', 'orange', Mat4::translation(0.0, 1.5, 0.0)->multiply(Mat4::scaling(1.0, 3.0, 1.0))->toArray(), 1, isStatic: true, staticKey: 'n', castShadows: false)]);
        self::assertSame(md5($noShadow), md5($near), 'a batch beyond its limit casts exactly like castShadows: false');
    }

    public function testDrawMeshShadowMaxDistanceFollowsTheCamera(): void
    {
        $renderer = $this->shadowRenderer();
        $groundMesh = $this->groundDraw(8.0);
        $boxAt = Mat4::translation(0.0, 1.5, 0.0)->multiply(Mat4::scaling(1.0, 3.0, 1.0));
        $limited = new DrawMesh('box', 'orange', $boxAt, shadowMaxDistance: 4.0);
        $unlimited = new DrawMesh('box', 'orange', $boxAt);
        $noCast = new DrawMesh('box', 'orange', $boxAt, castShadows: false);

        $close = new Vec3(0.0, 4.0, 3.0);   // ~4.7 m: inside 4 m + the box's radius
        $away = new Vec3(0.0, 5.0, 6.0);   // ~7.8 m: beyond

        self::assertSame(md5($this->frame($renderer, [$groundMesh, $unlimited], $close)), md5($this->frame($renderer, [$groundMesh, $limited], $close)), 'inside the limit it casts');
        self::assertSame([2, 2, 2], $renderer->shadowCascadeDrawStats()['instances']);

        // The same draws, packed once, when the camera has moved on: the limit is read every frame.
        self::assertSame(md5($this->frame($renderer, [$groundMesh, $noCast], $away)), md5($this->frame($renderer, [$groundMesh, $limited], $away)), 'beyond the limit it does not');
        self::assertSame([1, 1, 1], $renderer->shadowCascadeDrawStats()['instances']);

        $this->frame($renderer, [$groundMesh, $limited], $close);
        self::assertSame([2, 2, 2], $renderer->shadowCascadeDrawStats()['instances'], 'and it is back when the camera returns');
    }

    public function testShadowClassLimitComesFromTheSettings(): void
    {
        $classes = new ShadowCascades(classMaxDistance: [7 => 1.0]);
        $renderer = $this->shadowRenderer($classes);
        $ground = [$this->groundDraw(8.0)];

        $this->frame($renderer, [...$ground, self::box('c7', class: 7)]);
        self::assertSame([1, 1, 1], $renderer->shadowCascadeDrawStats()['instances'], 'class 7 is limited to 1 m: dropped at ~7 m');

        $this->frame($renderer, [...$ground, self::box('c8', class: 8)]);
        self::assertSame([2, 2, 2], $renderer->shadowCascadeDrawStats()['instances'], 'class 8 has no limit');

        $this->frame($renderer, [...$ground, new DrawMesh('box', 'orange', Mat4::translation(0.0, 1.5, 0.0), shadowClass: 7)]);
        self::assertSame([1, 1, 1], $renderer->shadowCascadeDrawStats()['instances'], 'DrawMesh has classes too');

        $renderer = $this->shadowRenderer();
        $this->frame($renderer, [...$ground, self::box('c7b', class: 7)]);
        self::assertSame([2, 2, 2], $renderer->shadowCascadeDrawStats()['instances'], 'a class means nothing without the setting');
    }
}
