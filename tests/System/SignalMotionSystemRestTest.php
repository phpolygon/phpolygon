<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\SignalSpin;
use PHPolygon\Component\Signals;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\SignalMotionSystem;
use PHPUnit\Framework\TestCase;

/**
 * A spin that is off and ramped down does nothing, so the system no longer looks at it (no view
 * test, no ramp step). The oracle runs one seeded sequence of switching, ramps and speeds through
 * a resting system and one that always steps, and compares every angle and rotation.
 */
final class SignalMotionSystemRestTest extends TestCase
{
    private const DT = 1.0 / 60.0;

    /** @return array{World, SignalMotionSystem, Signals, list<SignalSpin>, list<Transform3D>} */
    private function scene(bool $rest): array
    {
        $world = new World();
        $root = $world->createEntity();
        $signals = new Signals(['a' => false, 'b' => true, 'h' => false], ['rate' => 1.0]);
        $root->attach($signals);
        $root->attach(new Transform3D());
        $spins = [];
        $transforms = [];
        $variants = [
            ['runChannel' => 'a', 'rampUp' => 0.3, 'rampDown' => 0.5],
            ['runChannel' => 'a', 'rampUp' => 0.0, 'rampDown' => 0.0],
            ['runChannel' => 'b', 'haltChannel' => 'h', 'rampUp' => 0.2, 'rampDown' => 0.2],
            ['runChannel' => 'b', 'haltChannel' => 'h', 'speedChannel' => 'rate', 'rampUp' => 0.0, 'rampDown' => 1.0],
        ];
        foreach ($variants as $i => $v) {
            $e = $world->createEntity();
            $t = new Transform3D();
            $t->parentEntityId = $root->id;
            $e->attach($t);
            $spin = new SignalSpin(new Vec3(0, 1, 0), speed: 2.0 + $i, runChannel: $v['runChannel']);
            $spin->haltChannel = $v['haltChannel'] ?? '';
            $spin->speedChannel = $v['speedChannel'] ?? '';
            $spin->rampUp = $v['rampUp'];
            $spin->rampDown = $v['rampDown'];
            $e->attach($spin);
            $spins[] = $spin;
            $transforms[] = $t;
        }
        $system = new SignalMotionSystem();
        $system->rest = $rest;
        $world->addSystem($system);

        return [$world, $system, $signals, $spins, $transforms];
    }

    public function testRestedRunEqualsAnAlwaysSteppedRunOverASeededSequence(): void
    {
        [$wa, , $sa, $spinsA, $trA] = $this->scene(true);
        [$wb, , $sb, $spinsB, $trB] = $this->scene(false);

        mt_srand(404);
        $stoppedFrames = 0;
        for ($frame = 0; $frame < 600; $frame++) {
            $roll = mt_rand(0, 99);
            if ($roll < 4) {
                $v = mt_rand(0, 1) === 1;
                $sa->set('a', $v);
                $sb->set('a', $v);
            } elseif ($roll < 7) {
                $v = mt_rand(0, 1) === 1;
                $sa->set('b', $v);
                $sb->set('b', $v);
            } elseif ($roll < 9) {
                $v = mt_rand(0, 1) === 1;
                $sa->set('h', $v);
                $sb->set('h', $v);
            } elseif ($roll < 11) {
                $r = mt_rand(0, 30) / 10.0;
                $sa->setNumber('rate', $r);
                $sb->setNumber('rate', $r);
            }
            $wa->update(self::DT);
            $wb->update(self::DT);
            foreach ($spinsA as $i => $spinA) {
                self::assertSame($spinsB[$i]->angle, $spinA->angle, "angle $i, frame $frame");
                self::assertSame($spinsB[$i]->drive, $spinA->drive, "drive $i, frame $frame");
                self::assertSame($trB[$i]->rotation->toArray(), $trA[$i]->rotation->toArray(), "rotation $i, frame $frame");
                if ($spinA->drive === 0.0) {
                    $stoppedFrames++;
                }
            }
        }
        self::assertGreaterThan(200, $stoppedFrames, 'the sequence stands still often enough to test the rest');
    }
}
