<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\Awareness;
use PHPolygon\Component\AwarenessState;
use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\Health;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Event\AwarenessChanged;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\System\AwarenessSystem;
use PHPolygon\System\Physics3DSystem;
use PHPolygon\Tactics\NoiseBoard;
use PHPUnit\Framework\TestCase;

class AwarenessSystemTest extends TestCase
{
    private const float DT = 1.0 / 60.0;

    private World $world;

    private NoiseBoard $noises;

    private AwarenessSystem $system;

    /** @var list<AwarenessChanged> */
    private array $changes = [];

    public static function setUpBeforeClass(): void
    {
        // The Team enum lives in the Health component's file.
        class_exists(Health::class);
    }

    protected function setUp(): void
    {
        $this->world = new World();
        $this->world->addSystem(new Physics3DSystem());
        $this->noises = new NoiseBoard();
        $events = new EventDispatcher();
        $this->changes = [];
        $events->listen(AwarenessChanged::class, function (AwarenessChanged $e): void {
            $this->changes[] = $e;
        });
        $this->system = new AwarenessSystem($this->noises, events: $events);
    }

    public function testAnOpponentInTheConeRaisesSuspicionAndThenTheAlarm(): void
    {
        $this->actor(0.0, 10.0, Team::Player);
        $guard = $this->watcher(0.0, 0.0, new Awareness(sightRange: 20.0, fieldOfView: 90.0, nearGain: 1.0, farGain: 1.0, investigateAt: 0.3));

        $this->tick(1);
        $this->assertSame(AwarenessState::Unaware, $guard->state, 'one glance is not enough');
        $this->assertGreaterThan(0.0, $guard->suspicion);

        $this->tick(30);
        $this->assertSame(AwarenessState::Suspicious, $guard->state);
        $this->assertEquals(new Vec3(0.0, 0.0, 10.0), $guard->lastKnownPosition);

        $this->tick(40);
        $this->assertSame(AwarenessState::Alerted, $guard->state);
        $this->assertTrue($guard->seesTarget);
        $this->assertSame(
            [AwarenessState::Suspicious, AwarenessState::Alerted],
            array_map(static fn(AwarenessChanged $c): AwarenessState => $c->state, $this->changes),
        );
    }

    public function testNothingBehindTheBackOrBehindAWallOrTooFarIsSeen(): void
    {
        $this->actor(0.0, 10.0, Team::Player);
        $behind = $this->watcher(0.0, 20.0, new Awareness(sightRange: 30.0, fieldOfView: 90.0));
        $far = $this->watcher(0.0, -40.0, new Awareness(sightRange: 30.0, fieldOfView: 90.0));
        $walled = $this->watcher(10.0, 10.0, new Awareness(sightRange: 30.0, fieldOfView: 360.0));
        $this->wall(5.0, 10.0, 1.0, 6.0);

        $this->tick(120);

        $this->assertSame(0.0, $behind->suspicion);
        $this->assertSame(0.0, $far->suspicion);
        $this->assertSame(0.0, $walled->suspicion);
    }

    public function testTheConeFollowsTheFacing(): void
    {
        $this->actor(10.0, 0.0, Team::Player);
        $turned = $this->watcher(0.0, 0.0, new Awareness(fieldOfView: 60.0), yaw: M_PI / 2.0);
        $ahead = $this->watcher(0.0, 0.0, new Awareness(fieldOfView: 60.0));

        $this->tick(5);

        $this->assertGreaterThan(0.0, $turned->suspicion);
        $this->assertSame(0.0, $ahead->suspicion);
    }

    public function testANoiseSendsSomeoneToLookAndALoudOneAlarms(): void
    {
        $listener = $this->watcher(0.0, 0.0, new Awareness(sightRange: 0.0, investigateAt: 0.3));
        $deaf = $this->watcher(0.0, 1.0, new Awareness(sightRange: 0.0, hearing: 0.0));

        $this->noises->emit(new Vec3(8.0, 0.0, 0.0), radius: 10.0, strength: 0.5, team: Team::Player);
        $this->tick(1);

        $this->assertSame(AwarenessState::Suspicious, $listener->state);
        $this->assertEquals(new Vec3(8.0, 0.0, 0.0), $listener->lastKnownPosition);
        $this->assertFalse($listener->seesTarget);
        $this->assertSame(AwarenessState::Unaware, $deaf->state);

        $this->noises->emit(new Vec3(-30.0, 0.0, 0.0), radius: 10.0, strength: 1.0, team: Team::Player);
        $this->tick(1);
        $this->assertSame(AwarenessState::Suspicious, $listener->state, 'out of earshot');

        $this->noises->emit(new Vec3(-8.0, 0.0, 0.0), radius: 10.0, strength: 1.0, team: Team::Player);
        $this->tick(1);
        $this->assertSame(AwarenessState::Alerted, $listener->state);
        $this->assertEquals(new Vec3(-8.0, 0.0, 0.0), $listener->lastKnownPosition);
    }

    public function testNoisesOfTheOwnSideAreIgnored(): void
    {
        $listener = $this->watcher(0.0, 0.0, new Awareness(sightRange: 0.0));

        $this->noises->emit(new Vec3(1.0, 0.0, 0.0), radius: 10.0, team: Team::Enemy);
        $this->tick(1);

        $this->assertSame(AwarenessState::Unaware, $listener->state);
    }

    public function testShotsAreHeardOnce(): void
    {
        $weapon = new Weapon(noiseRadius: 50.0);
        $this->actor(0.0, -30.0, Team::Player)->attach($weapon);
        $listener = $this->watcher(0.0, 0.0, new Awareness(sightRange: 0.0));

        $this->tick(1);
        $this->assertSame(AwarenessState::Unaware, $listener->state);
        $weapon->shotsFired = 1;
        $this->tick(1);
        $this->assertSame(AwarenessState::Alerted, $listener->state);
        $this->assertSame(0, $weapon->shotsHeard, 'the shot counter of PerceptionSystem is left alone');
    }

    public function testAnAlarmTurnsIntoASearchAndIsForgotten(): void
    {
        $target = $this->actor(0.0, 10.0, Team::Player);
        $guard = $this->watcher(0.0, 0.0, new Awareness(nearGain: 100.0, farGain: 100.0, loseSightAfter: 1.0, forgetAfter: 3.0));
        $this->tick(2);
        $this->assertSame(AwarenessState::Alerted, $guard->state);

        $target->get(Transform3D::class)->position = new Vec3(0.0, 0.0, -100.0);
        $this->tick(50);
        $this->assertSame(AwarenessState::Alerted, $guard->state, 'not yet lost');
        $this->tick(20);
        $this->assertSame(AwarenessState::Searching, $guard->state);
        $this->assertEquals(new Vec3(0.0, 0.0, 10.0), $guard->lastKnownPosition, 'where it was last seen');

        $this->tick(130);
        $this->assertSame(AwarenessState::Unaware, $guard->state);
        $this->assertSame(0.0, $guard->suspicion);
        $this->assertNull($guard->lastKnownPosition);
        $this->assertNull($guard->targetId);
    }

    public function testWithoutAForgetTimeTheSearchNeverEnds(): void
    {
        $target = $this->actor(0.0, 10.0, Team::Player);
        $guard = $this->watcher(0.0, 0.0, new Awareness(nearGain: 100.0, farGain: 100.0, loseSightAfter: 1.0));
        $this->tick(2);
        $target->get(Transform3D::class)->position = new Vec3(0.0, 0.0, -100.0);

        $this->tick(3600);

        $this->assertSame(AwarenessState::Searching, $guard->state);
        $this->assertNotNull($guard->lastKnownPosition);
    }

    public function testASearchingGuardRaisesTheAlarmAsSoonAsItSeesSomebody(): void
    {
        $target = $this->actor(0.0, 10.0, Team::Player);
        $guard = $this->watcher(0.0, 0.0, new Awareness(nearGain: 100.0, farGain: 100.0, loseSightAfter: 0.5));
        $this->tick(2);
        $target->get(Transform3D::class)->position = new Vec3(0.0, 0.0, -100.0);
        $this->tick(60);
        $this->assertSame(AwarenessState::Searching, $guard->state);

        $target->get(Transform3D::class)->position = new Vec3(0.0, 0.0, 12.0);
        $this->tick(1);

        $this->assertSame(AwarenessState::Alerted, $guard->state);
    }

    public function testSuspicionFadesWhenNothingFollows(): void
    {
        $guard = $this->watcher(0.0, 0.0, new Awareness(sightRange: 0.0, investigateAt: 0.3, suspicionDecay: 0.5));
        $this->noises->emit(new Vec3(3.0, 0.0, 0.0), radius: 10.0, strength: 0.5, team: Team::Player);
        $this->tick(1);
        $this->assertSame(AwarenessState::Suspicious, $guard->state);

        $this->tick(90);

        $this->assertSame(AwarenessState::Unaware, $guard->state);
        $this->assertNull($guard->lastKnownPosition);
    }

    public function testBeingHurtRaisesTheAlarm(): void
    {
        $guard = $this->watcherEntity(0.0, 0.0, new Awareness(sightRange: 0.0));
        $this->tick(1);
        $guard->get(Health::class)->hp--;

        $this->tick(1);

        $this->assertSame(AwarenessState::Alerted, $guard->get(Awareness::class)->state);
        $this->assertEquals(new Vec3(0.0, 0.0, 0.0), $guard->get(Awareness::class)->lastKnownPosition, 'here is where it happened');
    }

    public function testSomebodyHurtFromNowhereStillCallsForHelp(): void
    {
        $guard = $this->watcherEntity(0.0, 0.0, new Awareness(sightRange: 0.0, callRadius: 10.0));
        $friend = $this->watcher(5.0, 0.0, new Awareness(sightRange: 0.0));
        $this->tick(1);
        $guard->get(Health::class)->hp--;

        $this->tick(1);

        $this->assertSame(AwarenessState::Alerted, $friend->state);
    }

    public function testACallSharesTheKnownPositionWithNearbyAlliesButIsNotPassedOn(): void
    {
        $this->actor(0.0, 5.0, Team::Player);
        $spotter = $this->watcher(0.0, 0.0, new Awareness(nearGain: 100.0, farGain: 100.0, callRadius: 10.0));
        $neighbour = $this->watcher(0.0, -9.0, new Awareness(sightRange: 0.0, callRadius: 10.0));
        $beyond = $this->watcher(0.0, -18.0, new Awareness(sightRange: 0.0, callRadius: 10.0));

        $this->tick(2);

        $this->assertSame(AwarenessState::Alerted, $spotter->state);
        $this->assertSame(AwarenessState::Alerted, $neighbour->state);
        $this->assertEquals(new Vec3(0.0, 0.0, 5.0), $neighbour->lastKnownPosition);
        $this->assertFalse($neighbour->seesTarget);
        $this->assertSame(AwarenessState::Unaware, $beyond->state);
    }

    public function testSightChecksSpreadOverTicksGainTheSame(): void
    {
        $this->actor(0.0, 10.0, Team::Player);
        $guard = $this->watcher(0.0, 0.0, new Awareness(nearGain: 0.5, farGain: 0.5));
        $system = new AwarenessSystem($this->noises, sightEveryTicks: 3);

        for ($i = 0; $i < 60; $i++) {
            $system->update($this->world, self::DT);
            if ($i === 0) {
                $this->world->update(self::DT);
            }
        }

        $this->assertEqualsWithDelta(0.5, $guard->suspicion, 0.05);
    }

    private function actor(float $x, float $z, Team $team): Entity
    {
        return $this->world->createEntity()
            ->attach(new Transform3D(new Vec3($x, 0.0, $z)))
            ->attach(new Health(maxHp: 5, team: $team));
    }

    private function watcherEntity(float $x, float $z, Awareness $awareness, float $yaw = 0.0): Entity
    {
        $entity = $this->actor($x, $z, Team::Enemy);
        $entity->get(Transform3D::class)->rotation = Quaternion::fromEuler(0.0, $yaw, 0.0);
        $entity->attach($awareness);

        return $entity;
    }

    private function watcher(float $x, float $z, Awareness $awareness, float $yaw = 0.0): Awareness
    {
        $this->watcherEntity($x, $z, $awareness, $yaw);

        return $awareness;
    }

    private function wall(float $x, float $z, float $width, float $depth): void
    {
        $this->world->createEntity()
            ->attach(new Transform3D(new Vec3($x, 1.0, $z)))
            ->attach(new BoxCollider3D(size: new Vec3($width, 6.0, $depth)));
    }

    private function tick(int $ticks): void
    {
        for ($i = 0; $i < $ticks; $i++) {
            $this->world->update(self::DT);
            $this->system->update($this->world, self::DT);
        }
    }
}
