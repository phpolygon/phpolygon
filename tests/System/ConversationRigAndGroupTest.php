<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Character\HumanoidGait;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Character\HaulRig;
use PHPolygon\Component\Conversation;
use PHPolygon\Component\HumanoidWalker;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\CurrentTransform;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\Social\ConversationTimeline;
use PHPolygon\System\HumanoidSocialRigSystem;
use PHPolygon\System\HumanoidWalkSystem;
use PHPolygon\System\IdleSocialSystem;
use PHPUnit\Framework\TestCase;

final class ConversationRigAndGroupTest extends TestCase
{
    private const float DT = 1.0 / 60.0;

    /** @return array<string, int> parts by name plus 'root' */
    private static function figure(World $world, string $name, Vec3 $at): array
    {
        $spec = new HumanoidSpec();
        $builder = new SceneBuilder();
        $root = $builder->entity($name)->with(new Transform3D(position: $at))->with(new NavMeshAgent())->with(new HumanoidWalker());
        foreach ((new HumanoidGait($spec))->pose(0.0, 0.0) as $part => [$pos, $rot]) {
            $root->child("{$name}_{$part}")->with(new Transform3D(position: $pos, rotation: $rot));
        }
        foreach ((new HaulRig($spec))->upperRest() as $part => [$pos, $rot]) {
            $root->child("{$name}_{$part}")->with(new Transform3D(position: $pos, rotation: $rot));
        }
        $made = $builder->materialize($world);
        $ids = ['root' => $made[$name]];
        foreach ($made as $key => $id) {
            if (str_starts_with($key, $name . '_')) {
                $ids[substr($key, strlen($name) + 1)] = $id;
            }
        }

        return $ids;
    }

    private function elapse(World $world, float $seconds): void
    {
        for ($i = (int) round($seconds / self::DT); $i > 0; $i--) {
            $world->update(self::DT);
        }
    }

    public function testAFigureThatStopsSettlesIntoTheStandPose(): void
    {
        $world = new World();
        $world->addSystem(new HumanoidWalkSystem());
        $ids = self::figure($world, 'W', new Vec3(0, 0, 0));
        $agent = $world->getComponent($ids['root'], NavMeshAgent::class);
        $agent->currentVelocity = new Vec3(1.5, 0.0, 0.0);
        $this->elapse($world, 0.4);
        $stand = (new HumanoidGait(new HumanoidSpec()))->pose(0.0, 0.0);
        $foot = fn (): Vec3 => $world->getComponent($ids['Foot_0'], Transform3D::class)->position;
        self::assertGreaterThan(0.02, abs($foot()->z - $stand['Foot_0'][0]->z), 'mid-stride');

        $agent->currentVelocity = Vec3::zero();
        $this->elapse($world, 0.1);
        $partway = abs($foot()->z - $stand['Foot_0'][0]->z);
        self::assertGreaterThan(0.0, $partway);
        $this->elapse($world, 0.5);
        self::assertEqualsWithDelta($stand['Foot_0'][0]->z, $foot()->z, 1e-9);
        self::assertEqualsWithDelta($stand['Foot_0'][0]->y, $foot()->y, 1e-9);
        $arm = $world->getComponent($ids['Arm_0'], Transform3D::class)->rotation;
        self::assertEqualsWithDelta(1.0, abs($arm->dot($stand['Arm_0'][1])), 1e-9);
    }

    public function testASettleTimeOfZeroStopsAtOnce(): void
    {
        $world = new World();
        $world->addSystem(new HumanoidWalkSystem());
        $ids = self::figure($world, 'W', new Vec3(0, 0, 0));
        $world->getComponent($ids['root'], HumanoidWalker::class)->settleSeconds = 0.0;
        $agent = $world->getComponent($ids['root'], NavMeshAgent::class);
        $agent->currentVelocity = new Vec3(1.5, 0.0, 0.0);
        $this->elapse($world, 0.4);
        $agent->currentVelocity = Vec3::zero();
        $this->elapse($world, self::DT);
        $stand = (new HumanoidGait(new HumanoidSpec()))->pose(0.0, 0.0);
        self::assertEqualsWithDelta($stand['Foot_0'][0]->z, $world->getComponent($ids['Foot_0'], Transform3D::class)->position->z, 1e-9);
    }

    public function testCurrentTransformSeesAMoveMadeEarlierInTheSameTick(): void
    {
        $world = new World();
        $parent = $world->createEntity();
        $parent->attach(new Transform3D(position: new Vec3(1, 0, 0)));
        $child = $world->createEntity();
        $child->attach(new Transform3D(position: new Vec3(0, 0, 2), parentEntityId: $parent->id));
        $parentT = $world->getComponent($parent->id, Transform3D::class);
        $parentT->worldMatrix = $parentT->getLocalMatrix();

        $parentT->position = new Vec3(10, 0, 0);
        $parentT->rotation = Quaternion::fromEuler(0.0, M_PI / 2, 0.0);
        $child->get(Transform3D::class)->worldMatrix = $child->get(Transform3D::class)->getLocalMatrix();

        $fresh = CurrentTransform::position($world, $child->id);
        // Local (0,0,2) turned a quarter about Y lands at +X: (10 + 2, 0, 0).
        self::assertEqualsWithDelta(12.0, $fresh->x, 1e-6);
        self::assertEqualsWithDelta(0.0, $fresh->z, 1e-6);
        $stale = $child->get(Transform3D::class)->getWorldMatrix()->getTranslation();
        self::assertEqualsWithDelta(0.0, $stale->x, 1e-6, 'the stored matrix is last tick\'s');
        self::assertEqualsWithDelta(15.0, CurrentTransform::point($world, $parent->id, new Vec3(0, 0, 5))->x, 1e-6);
        self::assertEqualsWithDelta(0.0, CurrentTransform::position($world, 9999)->x, 1e-9, 'unknown entity: identity');
    }

    public function testThreeFiguresTakeTurnsSpeakingAndFaceTheSpeaker(): void
    {
        $world = new World();
        $world->addSystem(new IdleSocialSystem());
        $ids = [];
        foreach ([[0, 0], [4, 0], [2, 4]] as $i => [$x, $z]) {
            $e = $world->createEntity();
            $e->attach(new Transform3D(position: new Vec3($x, 0, $z)));
            $ids[] = $e->id;
        }
        $halves = Conversation::startGroup($world, $ids, 21);
        self::assertCount(3, $halves);

        $speakers = [];
        $previous = -1;
        for ($i = 0; $i < 60 * 90; $i++) {
            $world->update(self::DT);
            $now = array_keys(array_filter($halves, static fn (Conversation $h): bool => $h->speaking));
            self::assertCount(1, $now, 'exactly one speaks');
            if ($now[0] !== $previous) {
                $speakers[] = $now[0];
                $previous = $now[0];
            }
            if ($i === 60 * 20) {
                $speaker = $now[0];
                foreach ($halves as $index => $half) {
                    if ($index === $speaker) {
                        continue;
                    }
                    $at = $world->getComponent($ids[$index], Transform3D::class)->position;
                    $to = $world->getComponent($ids[$speaker], Transform3D::class)->position;
                    $f = $world->getComponent($ids[$index], Transform3D::class)->rotation->rotateVec3(new Vec3(0, 0, 1));
                    $want = atan2($to->x - $at->x, $to->z - $at->z);
                    self::assertEqualsWithDelta(0.0, abs(\PHPolygon\Math\Angle::wrap(atan2($f->x, $f->z) - $want)), 0.05, 'a listener faces the speaker');
                }
            }
        }
        self::assertCount(3, array_unique($speakers), 'all three speak in 90 s');
        self::assertGreaterThan(6, count($speakers));
        foreach (array_keys($speakers) as $k) {
            if ($k > 0) {
                self::assertNotSame($speakers[$k - 1], $speakers[$k], 'never the same speaker twice in a row');
            }
        }
        $other = (new ConversationTimeline(21, participants: 3));
        $again = (new ConversationTimeline(21, participants: 3));
        self::assertEquals($other->at(47.0), $again->at(47.0));
        self::expectException(\InvalidArgumentException::class);
        Conversation::startGroup($world, $ids, 1, new ConversationTimeline(1));
    }

    public function testAFigureWalksUpToTheOthersAndTheCourseStartsOnArrival(): void
    {
        $world = new World();
        $world->addSystem(new IdleSocialSystem());
        $a = $world->createEntity();
        $a->attach(new Transform3D(position: new Vec3(0, 0, 0)));
        $b = $world->createEntity();
        $b->attach(new Transform3D(position: new Vec3(8, 0, 0)));
        $b->attach(new NavMeshAgent());
        [$ha, $hb] = Conversation::start($world, $a->id, $b->id, 3);
        $hb->gatherDistance = 1.5;
        $hb->walkSpeed = 2.0;

        $this->elapse($world, 1.0);
        self::assertTrue($hb->walking);
        self::assertSame(0.0, $ha->clock->seconds, 'the course waits');
        self::assertGreaterThan(1.0, $world->getComponent($b->id, NavMeshAgent::class)->currentVelocity->length());
        self::assertEqualsWithDelta(6.0, $world->getComponent($b->id, Transform3D::class)->position->x, 0.05);

        $this->elapse($world, 4.0);
        self::assertFalse($hb->walking);
        self::assertEqualsWithDelta(1.5, $world->getComponent($b->id, Transform3D::class)->position->x, 0.01);
        self::assertSame(0.0, $world->getComponent($b->id, NavMeshAgent::class)->currentVelocity->length());
        self::assertGreaterThan(0.0, $ha->clock->seconds, 'and now it runs');
    }

    public function testTheRigTurnsTheHeadNodsAndRaisesTheHandThenPutsEverythingBack(): void
    {
        $spec = new HumanoidSpec();
        $world = new World();
        $world->addSystem(new IdleSocialSystem());
        $world->addSystem(new HumanoidSocialRigSystem($spec));
        $a = self::figure($world, 'A', new Vec3(0, 0, 0));
        $b = self::figure($world, 'B', new Vec3(3, 0, 1));
        [$ha] = Conversation::start($world, $a['root'], $b['root'], 5);
        $stand = (new HumanoidGait($spec))->pose(0.0, 0.0);
        $rest = (new HaulRig($spec))->upperRest();

        $sawHead = false;
        $sawHand = false;
        $sawNod = false;
        $pitches = [];
        for ($i = 0; $i < 60 * 40; $i++) {
            $world->update(self::DT);
            $head = $world->getComponent($a['Head'], Transform3D::class);
            if (abs($ha->headYaw) > 0.1) {
                $f = $head->rotation->rotateVec3(new Vec3(0, 0, 1));
                self::assertEqualsWithDelta($ha->headYaw, atan2($f->x, $f->z), 0.1, 'the head follows headYaw');
                $sawHead = true;
            }
            $hand = $world->getComponent($a['Hand_0'], Transform3D::class)->position;
            $sawHand = $sawHand || $hand->sub($stand['Hand_0'][0])->length() > 0.15;
            $sawNod = $sawNod || $ha->gesture === 'nod';
            $pitches[] = $head->rotation->rotateVec3(new Vec3(0, 0, 1))->y;
        }
        self::assertTrue($sawHead);
        self::assertTrue($sawHand, 'the right hand comes up while A gestures');
        self::assertTrue($sawNod);
        self::assertGreaterThan(0.05, max($pitches) - min($pitches), 'the head nods');
        self::assertEqualsWithDelta(0.0, $world->getComponent($a['Hand_1'], Transform3D::class)->position->sub($stand['Hand_1'][0])->length(), 1e-9, 'the left arm is not touched');

        Conversation::stop($world, $a['root']);
        $this->elapse($world, 0.2);
        self::assertEqualsWithDelta(0.0, $world->getComponent($a['Hand_0'], Transform3D::class)->position->sub($stand['Hand_0'][0])->length(), 1e-9);
        self::assertEqualsWithDelta(1.0, abs($world->getComponent($a['Head'], Transform3D::class)->rotation->dot($rest['Head'][1])), 1e-9);
        foreach (HumanoidLayout::HEAD_PARTS as $part) {
            self::assertEqualsWithDelta(0.0, $world->getComponent($a[$part], Transform3D::class)->position->sub($rest[$part][0])->length(), 1e-9);
        }
    }
}
