<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\Conversation;
use PHPolygon\Component\HaulLink;
use PHPolygon\Component\IdleLook;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\RouteFollower;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Angle;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Social\ConversationBeat;
use PHPolygon\Social\ConversationTimeline;
use PHPolygon\System\HaulLinkSystem;
use PHPolygon\System\IdleSocialSystem;
use PHPolygon\System\RouteFollowerSystem;
use PHPolygon\Transport\RouteEnd;
use PHPUnit\Framework\TestCase;

final class RouteTurningAndSocialTest extends TestCase
{
    private const float DT = 1.0 / 60.0;

    private function yaw(World $world, int $id): float
    {
        $f = $world->getComponent($id, Transform3D::class)->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));

        return atan2($f->x, $f->z);
    }

    private function elapse(World $world, float $seconds): void
    {
        for ($i = (int) round($seconds / self::DT); $i > 0; $i--) {
            $world->update(self::DT);
        }
    }

    /** @return array{0: World, 1: int} */
    private function cart(float $rate): array
    {
        $world = new World();
        $world->addSystem(new RouteFollowerSystem());
        $cart = $world->createEntity();
        $follower = new RouteFollower([new Vec3(0, 0, 0), new Vec3(10, 0, 0), new Vec3(10, 0, 10)], 2.0, RouteEnd::Once, width: 1.0, length: 2.0);
        $follower->maxYawRate = $rate;
        $cart->attach(new Transform3D());
        $cart->attach($follower);

        return [$world, $cart->id];
    }

    public function testTheHeadingSnapsAtAVertexByDefault(): void
    {
        [$world, $cart] = $this->cart(0.0);
        $this->elapse($world, 4.9);
        self::assertEqualsWithDelta(M_PI / 2, $this->yaw($world, $cart), 1e-6);
        $this->elapse($world, 0.3);
        self::assertEqualsWithDelta(0.0, $this->yaw($world, $cart), 1e-6);
    }

    public function testAMaxYawRateTurnsTheCornerAsACurveAtMostThatFast(): void
    {
        [$world, $cart] = $this->cart(1.0);
        $last = null;
        $largest = 0.0;
        $turning = 0;
        for ($i = 0; $i < 600; $i++) {
            $world->update(self::DT);
            $yaw = $this->yaw($world, $cart);
            if ($last !== null) {
                $step = abs(Angle::wrap($yaw - $last));
                $largest = max($largest, $step);
                $turning += $step > 1e-9 && $yaw > 0.05 && $yaw < M_PI / 2 - 0.05 ? 1 : 0;
            }
            $last = $yaw;
        }
        self::assertLessThanOrEqual(1.0 * self::DT + 1e-9, $largest);
        self::assertGreaterThan(10, $turning, 'the corner takes several frames');
        self::assertEqualsWithDelta(0.0, $this->yaw($world, $cart), 1e-6, 'and ends on the new heading');
    }

    public function testAFigureRestsFacingAPointLetsGoAndTurnsBackWhenResumed(): void
    {
        $world = new World();
        $world->addSystem(new RouteFollowerSystem());
        $world->addSystem(new HaulLinkSystem());
        $cart = $world->createEntity();
        $cart->attach(new Transform3D());
        $cart->attach(new RouteFollower([new Vec3(0, 0, 0), new Vec3(40, 0, 0)], 1.0, RouteEnd::Once, width: 1.0, length: 2.0));
        $figure = $world->createEntity();
        $figure->attach(new Transform3D());
        $figure->attach(new NavMeshAgent());
        $link = HaulLink::push($cart->id, 0.5, 0.95, -1.0, 0.4);
        $figure->attach($link);

        $this->elapse($world, 1.0);
        self::assertEqualsWithDelta(M_PI / 2, $this->yaw($world, $figure->id), 1e-6, 'carrying: faces along the cart');
        $haul = $world->getComponent($figure->id, \PHPolygon\Component\HumanoidHaul::class);
        self::assertEqualsWithDelta(1.0, $haul->weight, 1e-9);

        $link->restLookingAt(new Vec3(0.0, 0.0, 50.0), new Vec3(1.2, 0.0, -1.0));
        $this->elapse($world, 0.1);
        self::assertGreaterThan(0.0, $haul->weight);
        self::assertLessThan(1.0, $haul->weight, 'the hands let go gradually');
        $this->elapse($world, 2.0);
        self::assertEqualsWithDelta(0.0, $haul->weight, 1e-9, 'hands free');
        $position = $world->getComponent($figure->id, Transform3D::class)->position;
        $bearing = atan2(0.0 - $position->x, 50.0 - $position->z);
        self::assertEqualsWithDelta($bearing, $this->yaw($world, $figure->id), 0.05, 'faces the point');

        $link->resume();
        $this->elapse($world, 0.1);
        self::assertGreaterThan(0.0, $haul->weight);
        $this->elapse($world, 3.0);
        self::assertEqualsWithDelta(1.0, $haul->weight, 1e-9);
        self::assertEqualsWithDelta(M_PI / 2, $this->yaw($world, $figure->id), 1e-6, 'back on the carrier heading');
        self::assertFalse($link->returning);
    }

    public function testTheConversationCourseIsAFunctionOfTheSeedAlone(): void
    {
        $a = new ConversationTimeline(7);
        $b = new ConversationTimeline(7);
        $other = new ConversationTimeline(8);
        $differs = false;
        $speakers = [];
        $gestures = 0;
        $nods = 0;
        for ($t = 0.0; $t < 120.0; $t += 0.05) {
            $beat = $a->at($t);
            self::assertEquals($beat, $b->at($t));
            $differs = $differs || $other->at($t) != $beat;
            $speakers[$beat->speaker] = true;
            $gestures += $beat->speakerGesture === ConversationBeat::GESTURE ? 1 : 0;
            $nods += $beat->listenerGesture === ConversationBeat::NOD ? 1 : 0;
            self::assertContains($beat->speakerGesture, ['', ConversationBeat::GESTURE]);
            self::assertContains($beat->listenerGesture, ['', ConversationBeat::NOD]);
        }
        self::assertTrue($differs);
        self::assertCount(2, $speakers, 'they take turns');
        self::assertGreaterThan(20, $gestures);
        self::assertGreaterThan(5, $nods);
        self::assertEquals($a->at(33.3), (new ConversationTimeline(7))->at(33.3), 'random access gives the same beat');
    }

    public function testTwoFiguresTurnToEachOtherAndTheTimeBetweenFramesDoesNotChangeTheCourse(): void
    {
        $courses = [];
        foreach ([1.0 / 60.0, 1.0 / 30.0] as $dt) {
            $world = new World();
            $world->addSystem(new IdleSocialSystem());
            $a = $world->createEntity();
            $a->attach(new Transform3D(position: new Vec3(0, 0, 0)));
            $b = $world->createEntity();
            $b->attach(new Transform3D(position: new Vec3(4, 0, 0)));
            [$ha, $hb] = Conversation::start($world, $a->id, $b->id, 11);
            $ha->gestureClips = $hb->gestureClips = ['g1', 'g2'];

            $seen = '';
            for ($i = 0; $i < (int) round(20.0 / $dt); $i++) {
                $world->update($dt);
                if (($i + 1) % (int) round(0.5 / $dt) === 0) {
                    $seen .= ($ha->speaking ? 'A' : 'B') . ($ha->gesture !== '' ? 'g' : '') . ($hb->gesture !== '' ? 'n' : '') . ',';
                }
            }
            $courses[] = $seen;
            self::assertEqualsWithDelta(M_PI / 2, $this->yawOf($world, $a->id), 0.01, 'A faces +X toward B');
            self::assertEqualsWithDelta(-M_PI / 2, $this->yawOf($world, $b->id), 0.01, 'B faces -X toward A');
            self::assertNotSame($ha->speaking, $hb->speaking);
        }
        self::assertSame($courses[0], $courses[1]);
    }

    public function testConversationClipsGoToThePosePlayerOncePerGesture(): void
    {
        \PHPolygon\Animation\PoseLibrary::registerRig('social_test', (new \PHPolygon\Animation\PoseRig())->joint('hip', null, new Vec3(0, 1, 0)));
        foreach (['talk', 'listen', 'wave', 'nod'] as $name) {
            \PHPolygon\Animation\PoseLibrary::registerClip($name, \PHPolygon\Animation\PoseClip::keyframes([[0.0, \PHPolygon\Animation\Pose::degrees([])], [1.0, \PHPolygon\Animation\Pose::degrees([])]]));
        }
        $world = new World();
        $world->addSystem(new IdleSocialSystem());
        $a = $world->createEntity();
        $a->attach(new Transform3D());
        $a->attach(new \PHPolygon\Component\PosePlayer('social_test'));
        $b = $world->createEntity();
        $b->attach(new Transform3D(position: new Vec3(0, 0, 3)));
        [$ha] = Conversation::start($world, $a->id, $b->id, 5);
        $ha->gestureClips = ['wave'];
        $ha->nodClips = ['nod'];
        $ha->speakClip = 'talk';
        $ha->listenClip = 'listen';

        $used = [];
        for ($i = 0; $i < 60 * 40; $i++) {
            $world->update(self::DT);
            $used[$world->getComponent($a->id, \PHPolygon\Component\PosePlayer::class)->clip] = true;
        }
        self::assertArrayHasKey('wave', $used);
        self::assertArrayHasKey('talk', $used);
        self::assertArrayHasKey('listen', $used);
    }

    public function testIdleLookWandersWithinItsRangeDeterministicallyAndYieldsToAConversation(): void
    {
        $run = function (int $seed): array {
            $world = new World();
            $world->addSystem(new IdleSocialSystem());
            $e = $world->createEntity();
            $e->attach(new Transform3D(rotation: Quaternion::fromEuler(0.0, 1.0, 0.0)));
            $look = new IdleLook($seed, range: 0.4, headRange: 0.6, period: 3.0);
            $e->attach($look);
            $yaws = [];
            $heads = [];
            for ($i = 0; $i < 60 * 60; $i++) {
                $world->update(self::DT);
                $yaws[] = $look->yaw;
                $heads[] = $look->headYaw;
            }

            return [$yaws, $heads, $this->yawOf($world, $e->id)];
        };
        [$yawsA, $headsA, $finalA] = $run(3);
        [$yawsB] = $run(3);
        [$yawsC] = $run(4);
        self::assertSame($yawsA, $yawsB);
        self::assertNotSame($yawsA, $yawsC);
        self::assertGreaterThan(0.2, max($yawsA) - min($yawsA), 'it does look around');
        foreach ($yawsA as $y) {
            self::assertLessThanOrEqual(0.4 + 1e-6, abs($y - 1.0));
        }
        foreach ($headsA as $h) {
            self::assertLessThanOrEqual(0.6 + 1e-6, abs($h));
        }
        self::assertEqualsWithDelta(end($yawsA), $finalA, 1e-6, 'written to the transform');

        $world = new World();
        $world->addSystem(new IdleSocialSystem());
        $a = $world->createEntity();
        $a->attach(new Transform3D());
        $look = new IdleLook(1);
        $a->attach($look);
        $b = $world->createEntity();
        $b->attach(new Transform3D(position: new Vec3(3, 0, 0)));
        Conversation::start($world, $a->id, $b->id, 2);
        $this->elapse($world, 1.0);
        self::assertSame(0.0, $look->time, 'a figure in a conversation does not wander');
        Conversation::stop($world, $a->id);
        self::assertFalse($world->hasComponent($b->id, Conversation::class));
        $this->elapse($world, 1.0);
        self::assertGreaterThan(0.9, $look->time);
    }

    private function yawOf(World $world, int $id): float
    {
        return $this->yaw($world, $id);
    }
}
