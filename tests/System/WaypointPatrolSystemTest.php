<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\Awareness;
use PHPolygon\Component\AwarenessState;
use PHPolygon\Component\Health;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\PatrolOrder;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\WaypointPatrol;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\PatrolPointReached;
use PHPolygon\Event\PatrolsMet;
use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;
use PHPolygon\System\NavigationSystem;
use PHPolygon\System\WaypointPatrolSystem;
use PHPUnit\Framework\TestCase;

class WaypointPatrolSystemTest extends TestCase
{
    private const float DT = 1.0 / 60.0;

    private World $world;

    private EventDispatcher $events;

    /** @var list<object> */
    private array $seen = [];

    private WaypointPatrolSystem $system;

    private NavigationSystem $navigation;

    public static function setUpBeforeClass(): void
    {
        class_exists(Health::class);
    }

    protected function setUp(): void
    {
        $this->world = new World();
        $this->events = new EventDispatcher();
        $this->seen = [];
        foreach ([PatrolPointReached::class, PatrolsMet::class] as $class) {
            $this->events->listen($class, function (object $e): void {
                $this->seen[] = $e;
            });
        }
        $this->system = new WaypointPatrolSystem(events: $this->events);
        $this->navigation = new NavigationSystem();
    }

    public function testALoopVisitsItsPointsInOrderAndWaits(): void
    {
        $guard = $this->guard(0.0, 0.0, new WaypointPatrol(points: [4.0, 0.0, 0.0, 4.0, 0.0, 4.0], waits: [1.0], speed: 4.0));

        // Agents slow down over their last second of walking.
        $this->simulate(130);
        $this->assertEqualsWithDelta(4.0, $this->position($guard)->x, 0.7);
        $this->assertSame([0], $this->reached());
        $at = $this->position($guard);
        $this->simulate(30);
        $this->assertEqualsWithDelta($at->z, $this->position($guard)->z, 0.3, 'it waits at the first point');

        $this->simulate(300);
        $this->assertSame([0, 1, 0], array_slice($this->reached(), 0, 3));
    }

    public function testPingPongTurnsBackAtTheEnds(): void
    {
        $this->guard(0.0, 0.0, new WaypointPatrol(
            points: [2.0, 0.0, 0.0, 4.0, 0.0, 0.0, 6.0, 0.0, 0.0],
            mode: PatrolOrder::PingPong,
            speed: 6.0,
        ));

        $this->simulate(700);

        $this->assertSame([0, 1, 2, 1, 0, 1], array_slice($this->reached(), 0, 6));
    }

    public function testRandomOrderFollowsFromTheSeed(): void
    {
        $order = function (int $seed): array {
            $this->setUp();
            $this->guard(0.0, 0.0, new WaypointPatrol(
                points: [2.0, 0.0, 0.0, 0.0, 0.0, 2.0, -2.0, 0.0, 0.0, 0.0, 0.0, -2.0],
                mode: PatrolOrder::Random,
                speed: 6.0,
                seed: $seed,
            ));
            $this->simulate(600);

            return $this->reached();
        };

        $first = $order(3);
        $this->assertSame($first, $order(3));
        $this->assertNotSame($first, $order(4));
        foreach (array_slice($first, 1) as $i => $index) {
            $this->assertNotSame($first[$i], $index, 'never the same point twice in a row');
        }
    }

    public function testAnAlarmedGuardIsLeftAloneAndResumesAfterwards(): void
    {
        $awareness = new Awareness(sightRange: 0.0);
        $guard = $this->guard(0.0, 0.0, new WaypointPatrol(points: [10.0, 0.0, 0.0], speed: 2.0));
        $guard->attach($awareness);
        $guard->get(NavMeshAgent::class)->speed = 5.0;
        $this->simulate(30);
        $this->assertSame(2.0, $guard->get(NavMeshAgent::class)->speed);

        $awareness->state = AwarenessState::Alerted;
        $this->simulate(1);
        $agent = $guard->get(NavMeshAgent::class);
        $this->assertFalse($agent->hasPath, 'the patrol leg is dropped');
        $this->assertSame(5.0, $agent->speed, 'its own speed is back');
        $agent->followPath([$this->position($guard), new Vec3(0.0, 0.0, 9.0)]);
        $this->simulate(30);
        $this->assertTrue($agent->hasPath, 'the brain path is not touched');

        $awareness->state = AwarenessState::Unaware;
        $this->simulate(600);
        $this->assertEqualsWithDelta(10.0, $this->position($guard)->x, 0.7);
    }

    public function testAGroupMovesAndHoldsTogether(): void
    {
        $leader = $this->guard(0.0, 0.0, new WaypointPatrol(points: [12.0, 0.0, 0.0, 12.0, 0.0, 12.0], waits: [2.0], speed: 4.0, group: 'a', slot: 0));
        $second = $this->guard(0.0, -6.0, new WaypointPatrol(speed: 4.0, group: 'a', slot: 1));
        $third = $this->guard(0.0, 6.0, new WaypointPatrol(speed: 4.0, group: 'a', slot: 2));

        $this->simulate(330);

        $this->assertSame([0], $this->reached(), 'one report for the group');
        foreach ([$second, $third] as $member) {
            $this->assertLessThan(3.0, sqrt($this->position($member)->distanceSquaredTo($this->position($leader))));
            $this->assertGreaterThan(0.8, sqrt($this->position($member)->distanceSquaredTo($this->position($leader))), 'not on top of each other');
        }
    }

    public function testAGroupGoesOnWithoutAMemberThatIsGone(): void
    {
        $leader = $this->guard(0.0, 0.0, new WaypointPatrol(points: [6.0, 0.0, 0.0, 0.0, 0.0, 0.0], speed: 4.0, group: 'a'));
        $second = $this->guard(0.0, -2.0, new WaypointPatrol(speed: 4.0, group: 'a', slot: 1));
        $leader->get(Health::class)->dead = true;

        $this->simulate(200);

        $this->assertGreaterThan(1.0, $this->position($second)->x, 'the next in line takes over the route');
    }

    public function testTwoPatrolsMeetWaitForEachOtherAndCanSwapPosts(): void
    {
        $sentry = $this->guard(0.0, 0.0, new WaypointPatrol(
            points: [1.0, 0.0, 0.0],
            meetings: ['post'],
            speed: 4.0,
            meetSeconds: 1.0,
            swapOnMeeting: true,
        ));
        $relief = $this->guard(-20.0, 0.0, new WaypointPatrol(
            points: [-1.0, 0.0, 0.0, -20.0, 0.0, 0.0],
            meetings: ['post', ''],
            speed: 4.0,
            meetSeconds: 1.0,
            swapOnMeeting: true,
        ));

        $this->simulate(200);
        $this->assertSame([], $this->met(), 'the sentry waits for the relief');

        $this->simulate(250);
        $this->assertCount(1, $this->met());
        $this->assertSame('post', $this->met()[0]->meeting);
        $this->assertSame([-1.0, 0.0, 0.0, -20.0, 0.0, 0.0], $sentry->get(WaypointPatrol::class)->points);
        $this->assertSame([1.0, 0.0, 0.0], $relief->get(WaypointPatrol::class)->points);

        $this->simulate(600);
        $this->assertContainsEquals(new PatrolPointReached($sentry->id, 1), $this->seen, 'the relieved sentry walks off');
        $this->assertEqualsWithDelta(1.0, $this->position($relief)->x, 0.7);
    }

    public function testAMeetingIsGivenUpAfterTheTimeout(): void
    {
        $guard = $this->guard(0.0, 0.0, new WaypointPatrol(
            points: [1.0, 0.0, 0.0, 6.0, 0.0, 0.0],
            meetings: ['nobody', ''],
            speed: 4.0,
            meetTimeout: 2.0,
        ));

        $this->simulate(400);

        $this->assertContains(1, $this->reached(), 'it walked on to the next point');
    }

    public function testTheWayCanBeSuppliedByTheGame(): void
    {
        $asked = [];
        $system = new WaypointPatrolSystem(walk: function (Entity $entity, Vec3 $to) use (&$asked): void {
            $asked[] = $to;
            $entity->get(NavMeshAgent::class)->followPath([$entity->get(Transform3D::class)->position, $to]);
        });
        $this->system = $system;
        $guard = $this->guard(0.0, 0.0, new WaypointPatrol(points: [4.0, 0.0, 0.0], speed: 4.0));

        $this->simulate(180);

        $this->assertEquals(new Vec3(4.0, 0.0, 0.0), $asked[0]);
        $this->assertEqualsWithDelta(4.0, $this->position($guard)->x, 0.7);
    }

    public function testAFormationPlaceInAWallFallsBackToTheRoutePoint(): void
    {
        $grid = new NavGrid(-10.0, -10.0, 20.0, 10.0);
        $grid->blockArea(-10.0, 0.7, 20.0, 10.0);
        $grid->blockArea(-10.0, -10.0, 20.0, -0.7);
        $this->system = new WaypointPatrolSystem(grid: $grid);
        $this->guard(0.0, 0.0, new WaypointPatrol(points: [8.0, 0.0, 0.0], speed: 4.0, group: 'a', spacing: 2.0));
        $second = $this->guard(0.0, 0.0, new WaypointPatrol(speed: 4.0, group: 'a', slot: 1, spacing: 2.0));

        $this->simulate(200);

        $this->assertEqualsWithDelta(0.0, $this->position($second)->z, 0.7);
    }

    private function guard(float $x, float $z, WaypointPatrol $patrol): Entity
    {
        return $this->world->createEntity()
            ->attach(new Transform3D(new Vec3($x, 0.0, $z)))
            ->attach(new Health(maxHp: 5, team: Team::Enemy))
            ->attach(new NavMeshAgent(speed: 1.0, acceleration: 100.0, stoppingDistance: 0.1))
            ->attach($patrol);
    }

    private function position(Entity $entity): Vec3
    {
        return $entity->get(Transform3D::class)->position;
    }

    private function simulate(int $ticks): void
    {
        for ($i = 0; $i < $ticks; $i++) {
            $this->system->update($this->world, self::DT);
            $this->navigation->update($this->world, self::DT);
        }
    }

    /** @return list<int> */
    private function reached(): array
    {
        return array_values(array_map(
            static fn(PatrolPointReached $e): int => $e->index,
            array_filter($this->seen, static fn(object $e): bool => $e instanceof PatrolPointReached),
        ));
    }

    /** @return list<PatrolsMet> */
    private function met(): array
    {
        return array_values(array_filter($this->seen, static fn(object $e): bool => $e instanceof PatrolsMet));
    }
}
