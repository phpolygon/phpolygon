<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Terrain;

use PHPolygon\Terrain\CoastField;
use PHPolygon\Terrain\CoastTexture;
use PHPUnit\Framework\TestCase;

/** A square seabed plate round a round island bakes a depth with straight edges and a cliff; shapeDepth() rounds it. */
final class CoastTextureShapeDepthTest extends TestCase
{
    private static function baked(): CoastTexture
    {
        // A round island of radius 40 m; the "seabed" is a flat plate (depth 0.1) out to a square of +-55 m, then deep.
        $field = new CoastField(static fn (float $x, float $z): ?float => hypot($x, $z) < 40.0 ? 3.0 : null, -120.0, 120.0, -120.0, 120.0, 1.0);
        $texture = new CoastTexture(-120.0, -120.0, 120.0, 120.0, 120, 120, 16.0, 48.0, 32.0);
        $texture->addField($field);

        return $texture->bake(static fn (float $x, float $z): float => abs($x) < 55.0 && abs($z) < 55.0 ? 0.1 : 30.0);
    }

    public function testTheBakedPlateHasACliffAtItsStraightEdge(): void
    {
        $t = self::baked();
        $inside = $t->sample(0.0, 52.0)['depth'];
        $outside = $t->sample(0.0, 58.0)['depth'];
        self::assertLessThan(1.0, $inside);
        self::assertGreaterThan(25.0, $outside);
    }

    public function testShapingTurnsTheCliffIntoAGradientAndKeepsEverythingElse(): void
    {
        $plain = self::baked();
        $shaped = self::baked()->shapeDepth(0.35, 24.0);

        $step = 0.0;
        $previous = null;
        for ($z = 42.0; $z <= 100.0; $z += 1.0) {
            $d = $shaped->sample(0.0, $z)['depth'];
            if ($previous !== null) {
                $step = max($step, abs($d - $previous));
            }
            $previous = $d;
        }
        self::assertLessThan(1.5, $step, 'no metre of the way out changes the depth by more than 1.5 m');
        self::assertGreaterThan(8.0, $shaped->sample(0.0, 70.0)['depth'], 'and it still becomes deep');
        // The diagonal crosses the plate's corner: the depth grows there too.
        $corner = [];
        for ($k = 30; $k <= 90; $k += 6) {
            $corner[] = $shaped->sample($k * 0.7071, $k * 0.7071)['depth'];
        }
        for ($i = 1; $i < count($corner); $i++) {
            self::assertGreaterThanOrEqual($corner[$i - 1] - 0.5, $corner[$i], 'depth never falls on the way out');
        }

        foreach ([[0.0, 0.0], [0.0, 30.0], [10.0, 100.0], [-110.0, 110.0]] as [$x, $z]) {
            $a = $plain->sample($x, $z);
            $b = $shaped->sample($x, $z);
            self::assertEqualsWithDelta($a['distance'], $b['distance'], 1e-9);
            self::assertEqualsWithDelta($a['coverage'], $b['coverage'], 1e-9);
        }
        self::assertEqualsWithDelta(0.0, $shaped->sample(0.0, 0.0)['depth'], 1e-9, 'land stays at 0');
    }

    public function testFeatheringTurnsTheCoverageBorderIntoARampAndTouchesNothingElse(): void
    {
        // Covered square +-60 m inside the raster, uncovered ring beyond (the island field only reaches 60 m).
        $field = new CoastField(static fn (float $x, float $z): ?float => hypot($x, $z) < 20.0 ? 3.0 : null, -60.0, 60.0, -60.0, 60.0, 1.0);
        $make = static function () use ($field): CoastTexture {
            $t = new CoastTexture(-200.0, -200.0, 200.0, 200.0, 200, 200, 16.0, 48.0, 32.0);

            return $t->addField($field)->bake(static fn (float $x, float $z): float => 30.0);
        };
        $plain = $make();
        $feathered = $make()->featherCoverage(40.0);

        $maxStep = 0.0;
        $prev = null;
        $low = 1.0;
        for ($x = 30.0; $x <= 120.0; $x += 1.0) {
            $c = $feathered->sample($x, 0.0)['coverage'];
            $maxStep = max($maxStep, $prev === null ? 0.0 : abs($c - $prev));
            $prev = $c;
            $low = min($low, $c);
        }
        $plainStep = abs($plain->sample(61.0, 0.0)['coverage'] - $plain->sample(59.0, 0.0)['coverage']);
        self::assertGreaterThan(0.9, $plainStep, 'baked: the border is one texel');
        self::assertLessThan(0.12, $maxStep, 'feathered: no metre changes the coverage by more than 0.12');
        self::assertLessThan(0.1, $low);
        self::assertGreaterThan(0.99, $feathered->sample(0.0, 0.0)['coverage']);
        self::assertEqualsWithDelta($plain->sample(70.0, 10.0)['depth'], $feathered->sample(70.0, 10.0)['depth'], 1e-9);
        self::assertEqualsWithDelta($plain->sample(70.0, 10.0)['distance'], $feathered->sample(70.0, 10.0)['distance'], 1e-9);
        self::assertSame($plain->rgba(), $make()->featherCoverage(0.0)->rgba(), 'no width, no change');
    }

    public function testATextureItIsNeverCalledOnIsUnchanged(): void
    {
        self::assertSame(self::baked()->rgba(), self::baked()->rgba());
        $a = self::baked();
        $before = $a->rgba();
        $a->shapeDepth(0.0, 0.0);
        self::assertSame($before, $a->rgba(), 'no floor and no softness changes nothing (depth never lowered)');
    }
}
