<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\Conversation;
use PHPolygon\Component\HaulerBrain;
use PHPolygon\Component\HaulLink;
use PHPolygon\Component\RouteFollower;
use PHPolygon\Component\Signals;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\HaulerBrainSystem;
use PHPolygon\System\RouteFollowerSystem;
use PHPolygon\Transport\HaulerJob;
use PHPolygon\Transport\RouteEnd;
use PHPUnit\Framework\TestCase;

/** The work cycle of a hauler: jobs by round, swaps at the home point, rests, paired breaks. */
final class HaulerBrainSystemTest extends TestCase
{
    private const float DT = 1.0 / 20.0;

    private World $world;
    private bool $paused = false;
    /** @var list<array{string, int}> every (key, round) the pick closure was asked for */
    private array $asked = [];

    /** A loop out along x and back: 16 m, home point at the origin; a stop at 8 m (the turn). */
    private static function job(string $name, float $stopSeconds, string $role, bool $social = false, ?Vec3 $look = null, float $z = 0.0): HaulerJob
    {
        return new HaulerJob(
            $name,
            [new Vec3(0.0, 0.0, $z), new Vec3(8.0, 0.0, $z), new Vec3(0.0, 0.0, $z)],
            [[8.0, $stopSeconds]],
            [$role],
            social: $social,
            lookAt: $look,
        );
    }

    /** @param array<string, array<string, HaulerJob>> $jobsByKey */
    private function build(array $jobsByKey, \Closure $pick): void
    {
        $this->world = new World();
        $this->world->addSystem(new RouteFollowerSystem());
        $system = new HaulerBrainSystem(
            static fn (string $key): array => $jobsByKey[$key] ?? [],
            function (HaulerBrain $b, int $round, array $jobs) use ($pick): string {
                $this->asked[] = [$b->key, $round];

                return $pick($b, $round, $jobs);
            },
            fn (): bool => $this->paused,
        );
        $system->chatSeconds = 2.0;
        $system->chatWait = 5.0;
        $this->world->addSystem($system);
    }

    private function hauler(string $key, string $partner = '', float $z = 0.0): int
    {
        $entity = $this->world->createEntity();
        $follower = new RouteFollower([new Vec3(0.0, 0.0, $z), new Vec3(1.0, 0.0, $z)], 2.0, RouteEnd::Loop);
        $entity->attach(new Transform3D(new Vec3(0.0, 0.0, $z)))->attach($follower)->attach(new Signals())->attach(new HaulerBrain($key, $partner));

        return $entity->id;
    }

    private function elapse(float $seconds): void
    {
        for ($i = (int) round($seconds / self::DT); $i > 0; $i--) {
            $this->world->update(self::DT);
        }
    }

    private function brain(int $id): HaulerBrain
    {
        return $this->world->getComponent($id, HaulerBrain::class);
    }

    public function testTheJobOfARoundComesFromThePickAndASwapHappensAtTheHomePoint(): void
    {
        $jobs = ['a' => self::job('work', 1.0, 'load'), 'b' => self::job('check', 1.0, HaulerJob::REST)];
        $jobs = ['h' => ['work' => $jobs['a'], 'check' => $jobs['b']]];
        $this->build($jobs, static fn (HaulerBrain $b, int $round): string => $round % 2 === 0 ? 'work' : 'check');
        $id = $this->hauler('h');
        $follower = $this->world->getComponent($id, RouteFollower::class);

        $this->elapse(0.1);
        self::assertSame('work', $this->brain($id)->job, 'round 0 takes the first job');
        self::assertSame('check', $this->brain($id)->queued, 'the next lap is queued while this one runs');
        self::assertSame(0, $this->brain($id)->round);

        $seen = ['work' => 0, 'check' => 0];
        $maxJump = 0.0;
        $last = $this->world->getComponent($id, Transform3D::class)->position;
        for ($i = 0; $i < 1200; $i++) {
            $this->world->update(self::DT);
            $now = $this->world->getComponent($id, Transform3D::class)->position;
            $maxJump = max($maxJump, hypot($now->x - $last->x, $now->z - $last->z));
            $last = $now;
            $seen[$this->brain($id)->job]++;
        }
        self::assertGreaterThan(3, $this->brain($id)->round, 'laps were counted');
        self::assertGreaterThan(0, $seen['work']);
        self::assertGreaterThan(0, $seen['check']);
        self::assertLessThan(0.5, $maxJump, 'no jump when one job takes over from another');
        self::assertGreaterThan(0, $follower->laps);
    }

    public function testItRestsAtARestStopOnlyAndEasesTheRestIn(): void
    {
        $this->build(['h' => ['w' => self::job('w', 4.0, HaulerJob::REST), 'x' => self::job('x', 4.0, 'load')]], static fn (HaulerBrain $b): string => 'w');
        $id = $this->hauler('h');
        $rested = false;
        $eased = false;
        for ($i = 0; $i < 400; $i++) {
            $this->world->update(self::DT);
            $b = $this->brain($id);
            if ($b->resting) {
                $rested = true;
                if ($b->rest > 0.0 && $b->rest < 1.0) {
                    $eased = true;
                }
            } elseif ($b->rest >= 1.0) {
                self::fail('the rest pose may not stay at full once the stop is left');
            }
        }
        self::assertTrue($rested);
        self::assertTrue($eased, 'the pose settles over time, it does not snap');
    }

    public function testAPausedWorldStandsStillAndADisabledHaulerIsParked(): void
    {
        $this->build(['h' => ['w' => self::job('w', 1.0, 'load')]], static fn (): string => 'w');
        $id = $this->hauler('h');
        $this->elapse(2.0);
        $x = $this->world->getComponent($id, Transform3D::class)->position->x;
        $clock = $this->world->getComponent($id, RouteFollower::class)->clock;
        $this->paused = true;
        $this->elapse(self::DT);
        $clock = $this->world->getComponent($id, RouteFollower::class)->clock;
        $x = $this->world->getComponent($id, Transform3D::class)->position->x;
        $this->elapse(2.0);
        // The brain runs after the follower system, so the pause takes hold one tick later.
        self::assertSame($clock, $this->world->getComponent($id, RouteFollower::class)->clock, 'paused: the clock stands');
        self::assertEqualsWithDelta($x, $this->world->getComponent($id, Transform3D::class)->position->x, 1e-6);
        $this->paused = false;
        $this->elapse(1.0);
        self::assertGreaterThan($clock, $this->world->getComponent($id, RouteFollower::class)->clock);
        $this->brain($id)->enabled = false;
        $this->elapse(self::DT);
        $clock = $this->world->getComponent($id, RouteFollower::class)->clock;
        $this->elapse(1.0);
        self::assertSame($clock, $this->world->getComponent($id, RouteFollower::class)->clock, 'disabled: parked');
        self::assertFalse($this->brain($id)->resting);
    }

    public function testTwoPartnersMeetAtTheirBreaksTalkForAtLeastTheChatTimeAndThenGoOn(): void
    {
        $break = static fn (): HaulerJob => self::job('break', 3.0, HaulerJob::REST, social: true);
        $this->build(['a' => ['break' => $break()], 'b' => ['break' => $break()]], static fn (): string => 'break');
        $a = $this->hauler('a', 'b', 0.0);
        $b = $this->hauler('b', 'a', 3.0);
        // The second one starts half a lap later: its break comes later than the first one's.
        $this->brain($b)->startClock = 2.0;

        $together = null;
        $talkSeconds = 0.0;
        $clockDuring = [];
        for ($i = 0; $i < 600; $i++) {
            $this->world->update(self::DT);
            $talking = $this->world->hasComponent($a, Conversation::class) && $this->world->hasComponent($b, Conversation::class);
            if ($talking) {
                $together ??= $i;
                $talkSeconds += self::DT;
                if ($talkSeconds < 1.5) {
                    $clockDuring[] = $this->world->getComponent($a, RouteFollower::class)->clock;
                }
            }
        }
        self::assertNotNull($together, 'both rested and the pair started a conversation');
        self::assertGreaterThanOrEqual(2.0, $talkSeconds, 'a chat lasts at least chatSeconds');
        self::assertLessThan(0.15, max($clockDuring) - min($clockDuring), 'the route clock waits during the first seconds of a chat');
        self::assertFalse($this->world->hasComponent($a, Conversation::class) && $this->world->hasComponent($b, Conversation::class) && !$this->brain($a)->resting, 'a conversation never outlives the rest');
    }

    public function testAFirstArrivalWaitsABoundedTimeForAPartnerThatNeverComes(): void
    {
        $this->build(['a' => ['break' => self::job('break', 1.0, HaulerJob::REST, social: true)], 'b' => ['idle' => self::job('idle', 1.0, 'load', z: 3.0)]], static fn (HaulerBrain $b): string => $b->key === 'a' ? 'break' : 'idle');
        $a = $this->hauler('a', 'b');
        $this->hauler('b', 'a', 3.0);
        $this->elapse(40.0);
        self::assertGreaterThan(0, $this->brain($a)->round, 'it went on after the wait and finished laps');
        self::assertFalse($this->world->hasComponent($a, Conversation::class));
    }

    public function testTheFigureOfACartRestsAtARestStopFacingTheMachineAndResumesAfterwards(): void
    {
        $look = new Vec3(4.0, 0.0, 6.0);
        $this->build(['h' => ['check' => self::job('check', 3.0, HaulerJob::REST, look: $look)]], static fn (): string => 'check');
        $cart = $this->hauler('h');
        $figure = $this->world->createEntity();
        $figure->attach(new Transform3D(new Vec3(0.0, 0.0, 0.0)))->attach(HaulLink::push($cart, 0.5, 0.95, -1.0, 0.4, 0.25));
        $this->brain($cart)->figureId = $figure->id;

        $restedFacing = false;
        $resumed = false;
        $wasResting = false;
        for ($i = 0; $i < 400; $i++) {
            $this->world->update(self::DT);
            $link = $this->world->getComponent($figure->id, HaulLink::class);
            if ($this->brain($cart)->resting) {
                $wasResting = true;
                $restedFacing = $restedFacing || ($link->isResting() && $link->restMode === 'point');
            } elseif ($wasResting && !$link->isResting()) {
                $resumed = true;
            }
        }
        self::assertTrue($restedFacing, 'the figure steps aside and faces the point while the hauler rests');
        self::assertTrue($resumed, 'and takes up the cart again when the stop is over');
    }
    public function testAPickThatNamesAnUnknownJobIsAnError(): void
    {
        $this->build(['h' => ['w' => self::job('w', 1.0, 'load')]], static fn (): string => 'nope');
        $this->hauler('h');
        $this->expectException(\RuntimeException::class);
        $this->elapse(0.2);
    }

    public function testAJobNeedsTwoPointsAndOneRolePerStop(): void
    {
        foreach ([
            static fn () => new HaulerJob('x', [new Vec3(0, 0, 0)]),
            static fn () => new HaulerJob('x', [new Vec3(0, 0, 0), new Vec3(1, 0, 0)], [[0.5, 1.0]], []),
        ] as $make) {
            try {
                $make();
                self::fail('expected an InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $job = self::job('j', 2.0, HaulerJob::REST);
        self::assertSame(8.0, $job->restDistance());
        self::assertTrue($job->isRest(0));
        self::assertFalse($job->isRest(null));
        self::assertNull(self::job('k', 1.0, 'load')->restDistance());
    }

    public function testTheBrainKeepsItsRoundThroughTheSerializer(): void
    {
        $brain = new HaulerBrain('h', 'p', 9, new Vec3(1200.0, 0.0, 0.0));
        $brain->round = 7;
        $serializer = new AttributeSerializer();
        $back = $serializer->fromArray($serializer->toArray($brain), HaulerBrain::class);
        self::assertInstanceOf(HaulerBrain::class, $back);
        self::assertSame(7, $back->round);
        self::assertSame('p', $back->partner);
        self::assertSame(9, $back->figureId);
        self::assertSame(1200.0, $back->offset->x);
    }
}
