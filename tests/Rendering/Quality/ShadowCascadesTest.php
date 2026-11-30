<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering\Quality;

use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Quality\ShadowCascades;

final class ShadowCascadesTest extends TestCase
{
    public function testDefaultsAreTheHistoricThreeCascades(): void
    {
        $c = new ShadowCascades();
        self::assertSame([15.0, 50.0, 150.0], $c->halfExtents);
        self::assertSame([], $c->resolutions);
        self::assertFalse($c->honourShadowDistance);
        self::assertTrue($c->isDefault());
        // Whatever the shadow distance is, the default layout does not move.
        self::assertSame([15.0, 50.0, 150.0], $c->extents(50.0));
        self::assertSame([15.0, 50.0, 150.0], $c->extents(10.0));
    }

    public function testExtentsAreNormalised(): void
    {
        self::assertSame([5.0, 20.0, 80.0], (new ShadowCascades([80, -3, 20, 5.0, 20.0]))->halfExtents);
        self::assertSame([10.0, 20.0, 30.0], (new ShadowCascades([40.0, 30.0, 20.0, 10.0]))->halfExtents, 'at most three, the smallest');
        self::assertSame(ShadowCascades::DEFAULT_HALF_EXTENTS, (new ShadowCascades([]))->halfExtents);
        self::assertSame(ShadowCascades::DEFAULT_HALF_EXTENTS, (new ShadowCascades([0.0, -1.0, NAN]))->halfExtents);
        self::assertSame([40.0], (new ShadowCascades([40.0]))->halfExtents, 'one cascade is allowed');
    }

    public function testShadowDistanceOnlyCapsWhenHonoured(): void
    {
        $c = new ShadowCascades(honourShadowDistance: true);
        self::assertSame([15.0, 50.0], $c->extents(50.0), 'a cascade that reaches the distance ends there');
        self::assertSame([15.0, 40.0], $c->extents(40.0), 'the reaching cascade shrinks to the distance');
        self::assertSame([12.0], $c->extents(12.0), 'a distance inside the first cascade leaves one');
        self::assertSame([15.0, 50.0, 150.0], $c->extents(400.0), 'cascades are not stretched');
        self::assertSame([15.0, 50.0, 150.0], $c->extents(0.0), 'no distance, no cap');
    }

    public function testResolutionsClampAndFallBackToTheTier(): void
    {
        $c = new ShadowCascades(resolutions: [100, 0, 99999, 4096]);
        self::assertSame([ShadowCascades::MIN_RESOLUTION, 0, ShadowCascades::MAX_RESOLUTION], $c->resolutions, 'clamped, a fourth entry dropped');
        self::assertSame(ShadowCascades::MIN_RESOLUTION, $c->resolutionOf(0, 2048));
        self::assertSame(2048, $c->resolutionOf(1, 2048), '0 keeps the tier');
        self::assertSame(2048, $c->resolutionOf(5, 2048), 'a missing entry keeps the tier');
        self::assertTrue($c->hasOwnResolution(0));
        self::assertFalse($c->hasOwnResolution(1));
    }

    public function testMaxDistanceIsTheStricterOfTheDrawAndItsClass(): void
    {
        $c = new ShadowCascades(classMaxDistance: [3 => 40.0, 4 => 0.0, 5 => -2.0]);
        self::assertSame([3 => 40.0], $c->classMaxDistance, 'non-positive limits mean none');
        self::assertSame(0.0, $c->maxDistanceOf(0.0, 0), 'unlimited');
        self::assertSame(25.0, $c->maxDistanceOf(25.0, 0), 'own limit only');
        self::assertSame(40.0, $c->maxDistanceOf(0.0, 3), 'class limit only');
        self::assertSame(25.0, $c->maxDistanceOf(25.0, 3), 'own limit stricter');
        self::assertSame(40.0, $c->maxDistanceOf(90.0, 3), 'class limit stricter');
        self::assertSame(0.0, $c->maxDistanceOf(0.0, 9), 'a class without an entry');
        self::assertFalse($c->isDefault());
    }

    public function testCullingSettingsAreNormalisedAndRoundTrip(): void
    {
        $c = new ShadowCascades(minCasterTexels: [0, -5, 30.0, 99.0], perCascadeCulling: false, classMaxDistance: [2 => 60]);
        self::assertSame([0.0, 0.0, 30.0], $c->minCasterTexels, 'at most three, negatives become 0');
        self::assertSame(30.0, $c->minTexelsOf(2));
        self::assertSame(0.0, $c->minTexelsOf(7));

        $back = GraphicsSettings::fromJson((new GraphicsSettings())->with(shadowCascades: $c)->toJson())->shadowCascades;
        self::assertFalse($back->perCascadeCulling);
        self::assertSame([0.0, 0.0, 30.0], $back->minCasterTexels);
        self::assertSame([2 => 60.0], $back->classMaxDistance);
        self::assertTrue((new ShadowCascades())->perCascadeCulling, 'on by default');
    }

    public function testJsonRoundTripAndDefaultsStayOutOfTheFile(): void
    {
        self::assertArrayNotHasKey('shadowCascades', (new GraphicsSettings())->toJson(), 'saved settings stay as they were');

        $custom = new ShadowCascades([10.0, 40.0], [1024, 0], true);
        $settings = (new GraphicsSettings())->with(shadowCascades: $custom);
        $json = $settings->toJson();
        self::assertArrayHasKey('shadowCascades', $json);

        $back = GraphicsSettings::fromJson($json)->shadowCascades;
        self::assertSame([10.0, 40.0], $back->halfExtents);
        self::assertSame([1024, 0], $back->resolutions);
        self::assertTrue($back->honourShadowDistance);

        self::assertTrue(GraphicsSettings::fromJson([])->shadowCascades->isDefault());
        self::assertTrue(GraphicsSettings::fromJson(['shadowCascades' => 'nonsense'])->shadowCascades->isDefault());
        self::assertTrue(ShadowCascades::fromJson(['halfExtents' => 'x'])->isDefault());
    }
}
