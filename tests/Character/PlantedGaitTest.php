<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Character;

use PHPolygon\Character\BodyDimensions;
use PHPolygon\Character\HumanoidGait;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Character\PlantedGait;
use PHPolygon\Component\HumanoidWalker;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\HumanoidWalkSystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Walking feet of the planted gait, measured on the poses the way the figure is drawn (the shoe box corners, the
 * travelled ground distance added to the forward axis): a planted foot keeps its contact edge on the same spot of
 * the floor and does not turn, the swing foot only travels forward and clears the floor, both legs can reach, and
 * short legs walk with a higher cadence.
 */
final class PlantedGaitTest extends TestCase
{
    private const SAMPLES = 400;

    /** @return iterable<string, array{0: BodyDimensions}> */
    public static function bodies(): iterable
    {
        yield 'default adult' => [new BodyDimensions()];
        yield 'short legs' => [new BodyDimensions(thighLength: 0.25, calfLength: 0.24, ankleHeight: 0.035, footWidth: 0.08, footHeight: 0.06, footDepth: 0.2, footForward: 0.04)];
        yield 'long legs' => [new BodyDimensions(thighLength: 0.5, calfLength: 0.48, ankleHeight: 0.06, footDepth: 0.31)];
    }

    #[DataProvider('bodies')]
    public function testPlantedFootKeepsItsContactEdgeStill(BodyDimensions $body): void
    {
        $gait = new HumanoidGait(new HumanoidSpec(body: $body), plantedFeet: true);
        $cycle = $gait->cycleDistance();
        self::assertNotNull($cycle);

        foreach ([0, 1] as $leg) {
            // Contact edge: the heel edge is down from heel strike until the heel lifts (own phase 0..0.36), the front
            // edge from the foot lying flat until toe-off (0.12..0.6).
            foreach (['heel' => [0.0, 0.34], 'front' => [0.14, 0.6]] as $edge => [$from, $to]) {
                $window = [];
                for ($i = 0; $i < 2 * self::SAMPLES; $i++) {
                    $c = $i / self::SAMPLES;
                    $own = $c + ($leg === 0 ? 0.5 : 0.0);
                    if ((int) floor($own) !== 1 || fmod($own, 1.0) < $from || fmod($own, 1.0) > $to) {
                        continue;
                    }
                    $corner = self::corner($gait, $body, $c, $leg, $edge === 'heel' ? -1.0 : 1.0);
                    $window[] = $corner;
                }
                self::assertGreaterThan(50, count($window));
                $z = array_column($window, 2);
                $y = array_column($window, 1);
                $x = array_column($window, 0);
                self::assertLessThan(0.004, self::spread($z), "leg {$leg} {$edge} edge slides on the floor (m)");
                self::assertLessThan(0.0001, self::spread($x), "leg {$leg} {$edge} edge drifts sideways (m)");
                self::assertLessThan(0.004, self::spread($y), "leg {$leg} {$edge} edge leaves the floor (m)");
                self::assertLessThan(0.004, self::spread([...array_map('abs', $y), 0.0]),"leg {$leg} {$edge} edge is not on the floor (m)");
            }
        }
    }

    #[DataProvider('bodies')]
    public function testFootDoesNotTurnAndLegChainReachesTheFoot(BodyDimensions $body): void
    {
        $gait = new HumanoidGait(new HumanoidSpec(body: $body), plantedFeet: true);
        for ($i = 0; $i < self::SAMPLES; $i++) {
            $poses = $gait->pose(2.0 * M_PI * $i / self::SAMPLES, 1.0);
            foreach ([0, 1] as $leg) {
                [$footPos, $footRot] = $poses["Foot_{$leg}"];
                // yaw: the shoe's long axis stays in the walking plane (no X component), the sole is not rolled sideways
                $forward = $footRot->rotateVec3(new Vec3(0.0, 0.0, 1.0));
                $side = $footRot->rotateVec3(new Vec3(1.0, 0.0, 0.0));
                self::assertEqualsWithDelta(0.0, $forward->x, 1e-9);
                self::assertEqualsWithDelta(0.0, $side->y, 1e-9);
                self::assertEqualsWithDelta(0.0, $side->z, 1e-9);

                // forward kinematics of thigh + shin ends at the ankle the shoe hangs from
                [$hip, $upperQ] = $poses["Leg_{$leg}"];
                [$knee, $lowerQ] = $poses["Shin_{$leg}"];
                $kneeFk = $hip->add($upperQ->rotateVec3(new Vec3(0.0, -$body->thighLength, 0.0)));
                self::assertEqualsWithDelta(0.0, $kneeFk->sub($knee)->length(), 1e-9);
                $ankle = $knee->add($lowerQ->rotateVec3(new Vec3(0.0, -$body->calfLength, 0.0)));
                $shoe = $ankle->add($footRot->rotateVec3(new Vec3(0.0, -$body->footDrop(), $body->footForward)));
                self::assertEqualsWithDelta(0.0, $shoe->sub($footPos)->length(), 1e-6, 'leg chain does not end at the ankle');
                // the hip joint stays where the figure's pelvis is
                self::assertEqualsWithDelta($body->hipHeight(), $hip->y, 1e-9);
            }
        }
    }

    #[DataProvider('bodies')]
    public function testSwingFootTravelsForwardAndClearsTheFloor(BodyDimensions $body): void
    {
        $gait = new HumanoidGait(new HumanoidSpec(body: $body), plantedFeet: true);
        foreach ([0, 1] as $leg) {
            $last = null;
            $lowest = INF;
            $highest = -INF;
            $swingSamples = 0;
            for ($i = 0; $i < 3 * self::SAMPLES; $i++) {
                $c = $i / self::SAMPLES;
                $own = fmod($c + ($leg === 0 ? 0.5 : 0.0), 1.0);
                foreach ([-1.0, 1.0] as $edge) {
                    $lowest = min($lowest, self::corner($gait, $body, $c, $leg, $edge)[1]);
                }
                if ($own < 0.6) {
                    $last = null;
                    continue;
                }
                $heel = self::corner($gait, $body, $c, $leg, -1.0);
                $front = self::corner($gait, $body, $c, $leg, 1.0);
                // both the heel edge and the front edge only go forward
                $z = [$heel[2], $front[2]];
                self::assertGreaterThan(($last[0] ?? -INF) - 1e-6, $z[0], "leg {$leg}: swing heel moves backwards at own phase {$own}");
                self::assertGreaterThan(($last[1] ?? -INF) - 1e-6, $z[1], "leg {$leg}: swing toe moves backwards at own phase {$own}");
                $last = $z;
                $highest = max($highest, $heel[1], $front[1]);
                $swingSamples++;
            }
            self::assertGreaterThan(100, $swingSamples);
            self::assertGreaterThan(-0.002, $lowest, "leg {$leg}: the shoe goes through the floor (m)");
            self::assertGreaterThan(0.02, $highest, "leg {$leg}: swing foot does not lift (m)");
            self::assertLessThan(0.4, $highest, "leg {$leg}: swing foot kicks too high (m)");
        }
    }

    #[DataProvider('bodies')]
    public function testBothLegsStayWithinReachOfTheFloor(BodyDimensions $body): void
    {
        $planted = new PlantedGait($body);
        for ($i = 0; $i < self::SAMPLES; $i++) {
            $c = $i / self::SAMPLES;
            foreach ([0, 1] as $leg) {
                $own = fmod($c + ($leg === 0 ? 0.5 : 0.0), 1.0);
                $reach = $planted->leg($c, $leg)['reach'];
                // Stance: the foot is on the floor and the knee does not lock (never out of reach). Swing: at the end the
                // foot is lifted a few millimetres instead of locking the knee.
                self::assertLessThan($own <= 0.6 ? 1.005 : 1.04, $reach, "leg {$leg} at own phase {$own}");
            }
        }
    }

    #[DataProvider('bodies')]
    public function testJointAnglesChangeSmoothlyOverTheWholeCycle(BodyDimensions $body): void
    {
        $planted = new PlantedGait($body);
        $limits = ['upper' => deg2rad(2.0), 'knee' => deg2rad(4.0), 'footPitch' => deg2rad(1.0)];
        foreach ([0, 1] as $leg) {
            // includes the wrap from the last sample back to the first, the stance -> swing hand-over and the swing clamp
            for ($i = 0; $i < self::SAMPLES; $i++) {
                $a = $planted->leg($i / self::SAMPLES, $leg);
                $b = $planted->leg((($i + 1) % self::SAMPLES) / self::SAMPLES, $leg);
                foreach ($limits as $joint => $limit) {
                    self::assertLessThan($limit, abs($a[$joint] - $b[$joint]), "leg {$leg} {$joint} jumps at sample {$i}");
                }
            }
        }
    }

    public function testShortLegsWalkWithAHigherCadence(): void
    {
        $adult = new PlantedGait(new BodyDimensions());
        $short = new PlantedGait(new BodyDimensions(thighLength: 0.3, calfLength: 0.28));
        $tiny = new PlantedGait(new BodyDimensions(thighLength: 0.1, calfLength: 0.1));
        $long = new PlantedGait(new BodyDimensions(thighLength: 0.5, calfLength: 0.5));

        self::assertLessThan($adult->cycleDistance(), $short->cycleDistance());
        self::assertGreaterThan($adult->strideRate(), $short->strideRate());
        // cadence at the same speed = speed / cycle distance; long legs keep the authored cycle, the factor is capped
        self::assertEqualsWithDelta(PlantedGait::REFERENCE_CYCLE, $long->cycleDistance(), 1e-9);
        self::assertEqualsWithDelta(PlantedGait::REFERENCE_CYCLE / PlantedGait::MAX_CADENCE_FACTOR, $tiny->cycleDistance(), 1e-9);
        self::assertEqualsWithDelta(2.0 * M_PI, $adult->strideRate() * $adult->cycleDistance(), 1e-9);
    }

    public function testStickGaitIsTheDefaultAndRestPoseIsUnchanged(): void
    {
        $spec = new HumanoidSpec();
        $stick = new HumanoidGait($spec);
        self::assertFalse($stick->hasPlantedFeet());
        self::assertNull($stick->strideRate());
        self::assertNull($stick->cycleDistance());
        self::assertSame(0.0, $stick->rootLift(1.0, 1.0));

        $planted = new HumanoidGait($spec, plantedFeet: true);
        foreach ($stick->pose(0.0, 0.0) as $name => [$pos, $rot]) {
            [$p2, $r2] = $planted->pose(0.0, 0.0)[$name];
            self::assertEqualsWithDelta(0.0, $pos->sub($p2)->length(), 1e-9, $name);
            self::assertEqualsWithDelta(1.0, abs($rot->dot($r2)), 1e-9, $name);
        }
        self::assertSame(0.0, $planted->rootLift(1.0, 0.0));
        self::assertLessThan(-0.01, $planted->rootLift(0.0, 1.0));
    }

    public function testWalkSystemKeepsFeetPlantedOnAFlatFloorAnyHeading(): void
    {
        $body = new BodyDimensions();
        $spec = new HumanoidSpec(body: $body);
        $builder = new SceneBuilder();
        $agent = new NavMeshAgent();
        $agent->currentVelocity = new Vec3(0.78, 0.0, 1.04); // 1.3 m/s along (0.6, 0.8)
        $root = $builder->entity('W')->with(new Transform3D(position: new Vec3(2.0, 0.0, -1.0)))->with($agent)->with(new HumanoidWalker());
        foreach ((new HumanoidGait($spec))->pose(0.0, 0.0) as $name => [$pos, $rot]) {
            $root->child("W_{$name}")->with(new Transform3D(position: $pos, rotation: $rot));
        }
        $world = new World();
        $map = $builder->materialize($world);
        $system = new HumanoidWalkSystem($spec, static fn (float $x, float $z, float $maxY): float => 0.0, plantedFeet: true);
        $rootT = $world->getComponent($map['W'], Transform3D::class);
        $walker = $world->getComponent($map['W'], HumanoidWalker::class);

        $gait = new HumanoidGait($spec, plantedFeet: true);
        $heading = new Vec3(0.6, 0.0, 0.8);
        $dt = 1.0 / 60.0;
        $heelWindow = [];
        $lowest = INF;
        $lastSwing = [null, null];
        for ($frame = 0; $frame < 60 * 4; $frame++) {
            $rootT->position = $rootT->position->add(new Vec3(0.78 * $dt, 0.0, 1.04 * $dt));
            $system->update($world, $dt);
            $cycles = $walker->phase / (2.0 * M_PI);
            foreach ([0, 1] as $leg) {
                $footT = $world->getComponent($map["W_Foot_{$leg}"], Transform3D::class);
                $own = $cycles + ($leg === 0 ? 0.5 : 0.0);
                $frac = fmod($own, 1.0);
                $heelWorld = null;
                $frontWorld = null;
                foreach ([-1.0, 1.0] as $edge) {
                    $local = $footT->position->add($footT->rotation->rotateVec3(new Vec3($body->footWidth / 2.0, -$body->footHeight / 2.0, $edge * $body->footDepth / 2.0)));
                    $world3 = $rootT->position->add($rootT->rotation->rotateVec3($local));
                    $lowest = min($lowest, $world3->y);
                    $edge < 0 ? $heelWorld = $world3 : $frontWorld = $world3;
                }
                self::assertNotNull($heelWorld);
                self::assertNotNull($frontWorld);
                if ($frac <= 0.34) {
                    $heelWindow[$leg][(int) floor($own)][] = $heelWorld;
                }
                if ($frac >= 0.6) { // swing: progress along the heading never goes backwards
                    $along = max($heelWorld->x * $heading->x + $heelWorld->z * $heading->z, $frontWorld->x * $heading->x + $frontWorld->z * $heading->z);
                    if ($lastSwing[$leg] !== null) {
                        self::assertGreaterThan($lastSwing[$leg] - 1e-4, $along, "leg {$leg} swing foot goes backwards");
                    }
                    $lastSwing[$leg] = $along;
                } else {
                    $lastSwing[$leg] = null;
                }
            }
        }

        self::assertGreaterThan(-0.001, $lowest, 'a shoe edge is below the floor (m)');
        $checked = 0;
        foreach ($heelWindow as $leg => $byCycle) {
            foreach ($byCycle as $cycle => $points) {
                if (count($points) < 12 || $cycle < 1) { // skip the first, partial window
                    continue;
                }
                $xs = array_map(static fn (Vec3 $p): float => $p->x, $points);
                $zs = array_map(static fn (Vec3 $p): float => $p->z, $points);
                $drift = hypot(max($xs) - min($xs), max($zs) - min($zs));
                self::assertLessThan(0.006, $drift, "leg {$leg} cycle {$cycle}: planted heel slides (m)");
                $checked++;
            }
        }
        self::assertGreaterThanOrEqual(4, $checked);
        // phase is tied to the distance walked: one cycle per cycleDistance()
        self::assertEqualsWithDelta(1.3 * 4.0 / $gait->cycleDistance(), $walker->phase / (2.0 * M_PI), 1e-6);
    }

    /** @param array<int, float> $values */
    private static function spread(array $values): float
    {
        return $values === [] ? 0.0 : max($values) - min($values);
    }

    /**
     * World position (x, y, z) of a bottom corner of the leg's shoe: $edge -1 = back edge, +1 = front edge. The figure
     * walked $c cycles along +Z at the height the gait gives it ({@see HumanoidGait::rootLift()}).
     *
     * @return array{0: float, 1: float, 2: float}
     */
    private static function corner(HumanoidGait $gait, BodyDimensions $body, float $c, int $leg, float $edge): array
    {
        $phase = 2.0 * M_PI * $c;
        [$pos, $rot] = $gait->pose($phase, 1.0)["Foot_{$leg}"];
        $p = $pos->add($rot->rotateVec3(new Vec3($body->footWidth / 2.0, -$body->footHeight / 2.0, $edge * $body->footDepth / 2.0)));

        return [$p->x, $p->y + $gait->rootLift($phase, 1.0), $p->z + (float) $gait->cycleDistance() * $c];
    }
}
