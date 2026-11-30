<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\MeshCollider3D;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\StagedDemonstration;
use PHPolygon\Component\StagedMover;
use PHPolygon\Component\StagedPart;
use PHPolygon\Component\StagedSignal;
use PHPolygon\Component\Signals;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\SceneLoaded;
use PHPolygon\Event\StagedDemonstrationFinished;
use PHPolygon\Event\StagedDemonstrationStarted;
use PHPolygon\Event\StagedProgressReverted;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Effects\EffectRegistry;
use PHPolygon\Staging\StagedDriver;
use PHPolygon\Staging\StagedPhase;
use PHPolygon\Staging\StagedPose;
use PHPolygon\System\Physics3DSystem;
use PHPolygon\System\StagedSceneSystem;
use PHPolygon\System\Transform3DSystem;
use PHPUnit\Framework\TestCase;

/**
 * The staged scene against a small workshop built here: a row of crates with a counter, a cart that
 * visits three markers, a walking light, a machine a driver poses, status lamps and a bridge.
 */
final class StagedSceneSystemTest extends TestCase
{
    private const float STEP = 0.05;
    private const array KEYS = ['crates', 'cart', 'steps', 'machine'];
    private const array MARKERS = [9.5, 12.0, 14.5];
    private const float CART_LEAD = 0.3;
    private const float CART_SPEED = 3.0;
    private const float CART_PAUSE = 0.35;

    private World $world;
    private EventDispatcher $events;
    private StagedSceneSystem $system;
    private WorkshopMachine $machine;
    private Transform3D $player;
    private CharacterController3D $controller;
    /** @var array<string, true> */
    private array $reached = [];
    private bool $hold = false;
    private bool $paused = false;
    private bool $reduced = false;
    private bool $available = true;
    private int $asked = 0;

    /** @var list<string> */
    private array $log = [];
    /** @var array<string, MeshRenderer> */
    private array $mesh = [];
    /** @var array<string, BoxCollider3D> */
    private array $box = [];
    /** @var array<string, Transform3D> */
    private array $mover = [];
    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->world = new World();
        $this->events = new EventDispatcher();
        $this->reached = [];
        $this->hold = $this->paused = $this->reduced = false;
        $this->available = true;
        $this->asked = 0;
        $this->log = [];
        $this->mesh = $this->box = $this->mover = $this->ids = [];

        $this->events->listen(StagedDemonstrationStarted::class, function (StagedDemonstrationStarted $e): void {
            $this->log[] = "started {$e->key}";
        });
        $this->events->listen(StagedDemonstrationFinished::class, function (StagedDemonstrationFinished $e): void {
            $this->log[] = ($e->cut ? 'cut ' : 'finished ') . $e->key;
        });
        $this->events->listen(StagedProgressReverted::class, function (StagedProgressReverted $e): void {
            $this->log[] = "reverted {$e->key}";
        });

        $this->player = new Transform3D(position: new Vec3(75.0, 2.65, 0.0));
        $this->controller = new CharacterController3D(height: 1.8, radius: 0.3);
        $this->world->createEntity()->attach($this->player)->attach($this->controller);

        foreach (self::KEYS as $key) {
            $this->world->createEntity()->attach(new StagedDemonstration(
                $key,
                anchor: new Vec3(75.0, 0.0, 0.0),
                duration: match ($key) {
                    'crates' => 0.6 + 0.4 * 10 + 0.5,
                    'steps' => 0.4 + 0.6 * 6 + 0.5,
                    default => null,
                },
            ));
        }

        for ($i = 0; $i < 10; $i++) {
            $this->part("crate_$i", new StagedPart('crates', onAt: 0.6 + 0.4 * $i));
        }
        for ($n = 1; $n <= 10; $n++) {
            $from = 0.6 + 0.4 * ($n - 1);
            $this->part("count_$n", new StagedPart('crates', onAt: $from, offAt: $n < 10 ? 0.6 + 0.4 * $n : null));
        }
        $this->part('lid', new StagedPart('crates', shownWhenOn: false), true);
        foreach ($this->visits() as $i => $at) {
            // The "down" marker is hidden once ON, the "up" marker shown: both turn ON as the cart arrives.
            $this->part("down_$i", new StagedPart('cart', shownWhenOn: false, onAt: $at), true);
            $this->part("up_$i", new StagedPart('cart', onAt: $at));
        }
        for ($i = 1; $i <= 6; $i++) {
            $from = 0.4 + 0.6 * ($i - 1);
            $this->part("mark_$i", new StagedPart('steps', onAt: $from, offAt: $i % 2 === 1 ? 0.4 + 0.6 * $i : null));
        }
        for ($i = 1; $i <= 3; $i++) {
            $this->part("ring_$i", new StagedPart('machine', driver: 'machine', tag: (string) $i));
        }
        $this->part('flag', new StagedPart('machine', late: true));
        foreach (self::KEYS as $key) {
            $this->part("{$key}_off", new StagedPart($key, shownWhenOn: false, late: true), true);
            $this->part("{$key}_on", new StagedPart($key, late: true));
        }

        $this->addMover('cart', $this->cartMover());
        $this->addMover('arm', new StagedMover(
            'machine',
            rest: new Vec3(63.1, 2.2, -8.0),
            end: new Vec3(81.1, 2.2, -8.0),
            repeats: true,
            driver: 'machine',
        ));

        $this->machine = new WorkshopMachine();
        $this->system = new StagedSceneSystem(
            progress: function (string $key): bool {
                $this->asked++;

                return isset($this->reached[$key]);
            },
            events: $this->events,
            hold: fn (): bool => $this->hold,
            paused: fn (): bool => $this->paused,
            reducedMotion: fn (): bool => $this->reduced,
            available: fn (): bool => $this->available,
            drivers: ['machine' => $this->machine],
        );
    }

    // ─── Rest and restore ─────────────────────────────────────────────────

    public function testAnUnreachedKeyKeepsTheRestState(): void
    {
        $this->tick(1.0);

        $this->assertRestState();
        self::assertSame([], $this->log);
    }

    public function testReachedProgressShowsTheEndStateAtOnceAndSilently(): void
    {
        $this->reach(...self::KEYS);
        $this->tick();

        $this->assertEndState();
        self::assertSame([], $this->log);
    }

    public function testProgressWithoutACompletionIsSilent(): void
    {
        $this->tick();
        $this->reach('crates');
        $this->tick();

        self::assertSame([10], $this->visible('count_%d', 1, 10));
        self::assertSame([], $this->log);
    }

    public function testRestoreDropsAWaitingDemonstration(): void
    {
        $this->tick();
        $this->hold = true;
        $this->solve('crates');
        $this->tick();
        $this->system->restore();
        $this->tick();

        self::assertSame([10], $this->visible('count_%d', 1, 10));
        self::assertSame([], $this->log);
    }

    public function testRestoreCutsARunningDemonstration(): void
    {
        $this->tick();
        $this->solve('crates');
        $this->tick(1.0);
        $this->system->restore();

        self::assertSame(['started crates', 'cut crates'], $this->log);
        $this->tick();
        self::assertSame([10], $this->visible('count_%d', 1, 10));
    }

    public function testLostProgressReturnsToTheRestState(): void
    {
        $this->reach(...self::KEYS);
        $this->tick();
        $this->reached = [];
        $this->tick();

        $this->assertRestState();
        self::assertSame(['reverted crates', 'reverted cart', 'reverted machine', 'reverted steps'], $this->sorted($this->log, ['crates', 'cart', 'machine', 'steps']));
    }

    public function testProgressTakenBackBeforeItWasShownIsForgottenSilently(): void
    {
        $this->tick();
        $this->hold = true;
        $this->solve('crates');
        $this->tick();
        $this->reached = [];
        $this->hold = false;
        $this->tick();

        $this->assertRestState();
        self::assertSame([], $this->log);
    }

    public function testASceneLoadRebuildsAndAppliesSilently(): void
    {
        $this->reach('cart');
        $this->tick();
        $this->events->dispatch(new SceneLoaded('workshop'));
        $this->tick();

        self::assertEqualsWithDelta(17.0, $this->mover['cart']->position->z, 1e-6);
        self::assertSame([0, 1, 2], $this->visible('up_%d', 0, 2));
        self::assertSame([], $this->log);
    }

    public function testNothingHappensWhileTheProgressCannotBeRead(): void
    {
        $this->reach(...self::KEYS);
        $this->tick();
        $this->available = false;
        $this->reached = [];
        $this->tick(1.0);

        $this->assertEndState();
    }

    public function testClearingTheWorldCutsTheDemonstration(): void
    {
        $this->world->addSystem($this->system);
        $this->world->update(self::STEP);
        $this->solve('crates');
        $this->world->update(self::STEP);
        $this->world->clear();

        self::assertSame(['started crates', 'cut crates'], $this->log);
        self::assertNull($this->system->demonstrating());
    }

    // ─── Demonstrations ───────────────────────────────────────────────────

    public function testTheDemonstrationWaitsWhileHeld(): void
    {
        $this->tick();
        $this->hold = true;
        $this->solve('crates');
        $this->tick(10.0);
        $this->assertRestState();

        $this->hold = false;
        $this->tick();
        self::assertSame('crates', $this->system->demonstrating());
        self::assertFalse($this->mesh['lid']->visible, 'the lid opens as the demonstration starts');
        self::assertTrue($this->mesh['crates_off']->visible, 'the lamp waits for the end');
    }

    public function testCratesAppearOneByOneWithTheCounter(): void
    {
        $this->tick();
        $this->solve('crates');
        $seen = [];
        for ($i = 0; $i < 140; $i++) {
            $this->tick();
            $crates = $this->visible('crate_%d', 0, 9);
            self::assertSame($crates === [] ? [] : range(0, count($crates) - 1), $crates);
            self::assertSame($crates === [] ? [] : [count($crates)], $this->visible('count_%d', 1, 10));
            $seen[count($crates)] = true;
        }

        self::assertSame(range(0, 10), array_keys($seen), 'every length from 0 to 10 was on screen');
        self::assertTrue($this->mesh['crates_on']->visible);
        self::assertSame(['started crates', 'finished crates'], $this->log);
    }

    public function testADeclaredDurationIsKept(): void
    {
        $this->tick();
        $this->solve('crates');
        $this->tick(); // starts at time 0
        $this->tick(5.0);
        self::assertSame('crates', $this->system->demonstrating());
        $this->tick(0.15);

        self::assertNull($this->system->demonstrating());
    }

    public function testADerivedDurationEndsATailAfterTheLastDeclaredTime(): void
    {
        $durations = [];
        $this->events->listen(StagedDemonstrationStarted::class, function (StagedDemonstrationStarted $e) use (&$durations): void {
            $durations[$e->key] = $e->duration;
        });
        $this->tick();
        $this->solve('cart');
        $this->tick();

        self::assertEqualsWithDelta(self::CART_LEAD + 10.0 / self::CART_SPEED + 3 * self::CART_PAUSE + 0.5, $durations['cart'], 1e-9);
    }

    public function testMarkersFlipAsTheCartVisitsThem(): void
    {
        $this->tick();
        $this->solve('cart');
        $flippedAt = [];
        for ($i = 0; $i < 160; $i++) {
            $this->tick();
            foreach ($this->visible('up_%d', 0, 2) as $marker) {
                $flippedAt[$marker] ??= $this->mover['cart']->position->z;
            }
            self::assertCount(3, [...$this->visible('up_%d', 0, 2), ...$this->visible('down_%d', 0, 2)]);
        }

        foreach (self::MARKERS as $i => $z) {
            self::assertEqualsWithDelta($z, $flippedAt[$i], 0.2, "marker {$i}");
        }
        self::assertEqualsWithDelta(17.0, $this->mover['cart']->position->z, 1e-6);
    }

    public function testTheLightWalksTheStepsAndLeavesTheEvenMarks(): void
    {
        $this->tick();
        $this->solve('steps');
        $states = [];
        for ($i = 0; $i < 110; $i++) {
            $this->tick();
            $states[implode(',', $this->visible('mark_%d', 1, 6))] = true;
        }

        self::assertSame(['', '1', '2', '2,3', '2,4', '2,4,5', '2,4,6'], array_map('strval', array_keys($states)));
    }

    public function testEveryDemonstrationRunsOnce(): void
    {
        $this->tick();
        $this->solve('crates');
        $this->tick(8.0);
        $this->solve('crates');
        $this->tick();

        self::assertNull($this->system->demonstrating());
        self::assertSame(['started crates', 'finished crates'], $this->log);
    }

    public function testQueuedDemonstrationsPlayOneAfterTheOther(): void
    {
        $this->tick();
        $this->hold = true;
        $this->solve('crates');
        $this->solve('steps');
        $this->hold = false;
        $this->tick(2.0);
        self::assertSame([], $this->visible('mark_%d', 1, 6));
        $this->tick(12.0);

        self::assertSame([2, 4, 6], $this->visible('mark_%d', 1, 6));
        self::assertSame(['started crates', 'finished crates', 'started steps', 'finished steps'], $this->log);
    }

    public function testPauseStandsStill(): void
    {
        $this->tick();
        $this->solve('crates');
        $this->tick(1.5);
        $before = $this->visible('crate_%d', 0, 9);
        $this->paused = true;
        $this->tick(5.0);

        self::assertNotSame([], $before);
        self::assertSame($before, $this->visible('crate_%d', 0, 9));
    }

    public function testReducedMotionShowsTheEndStateAtOnce(): void
    {
        $this->reduced = true;
        $this->tick();
        $this->solve(...self::KEYS);
        $this->tick();
        $this->assertEndState();

        $this->tick(60.0);
        $this->assertEndState();
        self::assertSame([], $this->log);
    }

    public function testReducedMotionDefaultsToTheEngineSetting(): void
    {
        $system = new StagedSceneSystem(fn (string $key): bool => isset($this->reached[$key]));
        $system->update($this->world, self::STEP);
        EffectRegistry::setReducedMotion(true);
        try {
            $this->reach('crates');
            $system->completed('crates');
            $system->update($this->world, self::STEP);
            self::assertNull($system->demonstrating());
            self::assertTrue($system->isSettled('crates'));
        } finally {
            EffectRegistry::setReducedMotion(false);
        }
    }

    public function testAFarPlayerGetsTheEndStateAtOnceAndSilently(): void
    {
        $this->tick();
        $this->player->position = new Vec3(10.0, 2.65, 0.0);
        $this->solve('crates');
        $this->tick();

        self::assertSame([10], $this->visible('count_%d', 1, 10));
        self::assertSame([], $this->log);
    }

    public function testWalkingAwayCutsTheDemonstration(): void
    {
        $this->tick();
        $this->solve('crates');
        $this->tick(1.0);
        $this->player->position = new Vec3(34.0, 2.65, 0.0);
        $this->tick();

        self::assertSame([10], $this->visible('count_%d', 1, 10));
        self::assertSame(['started crates', 'cut crates'], $this->log);
    }

    public function testProgressTakenBackDuringTheDemonstrationRevertsIt(): void
    {
        $this->tick();
        $this->solve('crates');
        $this->tick(1.0);
        $this->reached = [];
        $this->tick();

        $this->assertRestState();
        self::assertSame(['started crates', 'reverted crates'], $this->log);
    }

    public function testTheAnchorIsDerivedFromThePartsWhenNoneIsDeclared(): void
    {
        $this->part('far_lamp', new StagedPart('far'), false, new Transform3D(position: new Vec3(200.0, 0.0, 0.0)));
        $this->part('near_lamp', new StagedPart('near'), false, new Transform3D(position: new Vec3(70.0, 30.0, 0.0)));
        $this->tick();
        $this->solve('far', 'near');
        $this->tick();

        self::assertTrue($this->system->isSettled('far'));
        self::assertSame('near', $this->system->demonstrating());
    }

    public function testACompletionOfAKeyNobodyUsesSettlesSilently(): void
    {
        $this->tick();
        $this->solve('elsewhere');
        $this->tick();

        self::assertNull($this->system->demonstrating());
        self::assertSame([], $this->log);
    }

    // ─── Driver ───────────────────────────────────────────────────────────

    public function testTheDriverPlaysItsOwnProgram(): void
    {
        $this->machine->turn = M_PI_2;
        $this->tick();
        $this->solve('machine');
        $rings = [];
        $highest = 0.0;
        for ($i = 0; $i < 100; $i++) {
            $this->tick();
            $highest = max($highest, $this->mover['arm']->position->y);
            $rings[count($this->visible('ring_%d', 1, 3))] = true;
            if ($this->system->demonstrating() !== null) {
                self::assertFalse($this->mesh['flag']->visible, 'a late part waits for the end');
            }
        }

        self::assertSame([0, 1, 2, 3], array_keys($rings));
        self::assertGreaterThan(3.0, $highest);
        self::assertEqualsWithDelta(81.1, $this->mover['arm']->position->x, 1e-6);
        self::assertTrue($this->mover['arm']->rotation->equals(Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), M_PI_2)));
        self::assertTrue($this->mesh['flag']->visible);
    }

    public function testASettledDriverMayChangeItsMindWithoutADemonstration(): void
    {
        $this->reach('machine');
        $this->tick();
        self::assertTrue($this->mover['arm']->rotation->equals(Quaternion::identity()));

        $this->machine->turn = -M_PI_2;
        $this->solve('machine');
        $this->tick();

        self::assertTrue($this->mover['arm']->rotation->equals(Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), -M_PI_2)));
        self::assertSame([], $this->log);
    }

    public function testTheDriverIsBoundToItsPartsAndMovers(): void
    {
        $this->tick();

        self::assertSame([$this->ids['ring_1'], $this->ids['ring_2'], $this->ids['ring_3']], $this->machine->boundParts);
        self::assertSame([$this->ids['arm']], $this->machine->boundMovers);
    }

    // ─── Quiet repeat ─────────────────────────────────────────────────────

    public function testANearPlayerSeesAQuietRepeat(): void
    {
        $this->reach('cart');
        $this->tick($this->system->repeatInterval - 0.5);
        self::assertEqualsWithDelta(17.0, $this->mover['cart']->position->z, 1e-6);
        $this->tick(2.0);

        self::assertSame('cart', $this->system->repeating());
        self::assertLessThan(16.0, $this->mover['cart']->position->z);
        self::assertSame([0, 1, 2], $this->visible('up_%d', 0, 2), 'only the cart moves');
        $this->tick(8.0);
        self::assertEqualsWithDelta(17.0, $this->mover['cart']->position->z, 1e-6);
        self::assertNull($this->system->repeating());
        self::assertSame([], $this->log, 'a repeat is quiet');
    }

    public function testNoRepeatFarAway(): void
    {
        $this->player->position = new Vec3(40.0, 2.65, 0.0);
        $this->reach('cart');
        $this->tick($this->system->repeatInterval + 2.0);

        self::assertEqualsWithDelta(17.0, $this->mover['cart']->position->z, 1e-6);
    }

    public function testNoRepeatWhileHeld(): void
    {
        $this->reach('cart');
        $this->hold = true;
        $this->tick($this->system->repeatInterval + 2.0);

        self::assertNull($this->system->repeating());
    }

    public function testWalkingAwayEndsTheRepeatAtTheEnd(): void
    {
        $this->reach('cart');
        $this->tick($this->system->repeatInterval + 1.0);
        self::assertSame('cart', $this->system->repeating());
        $this->player->position = new Vec3(40.0, 2.65, 0.0);
        $this->tick();

        self::assertEqualsWithDelta(17.0, $this->mover['cart']->position->z, 1e-6);
    }

    public function testRepeatingKeysTakeTurns(): void
    {
        $this->reach('cart', 'machine');
        $order = [];
        $last = null;
        for ($i = 0; $i < 1400; $i++) {
            $this->tick();
            $now = $this->system->repeating();
            if ($now !== null && $now !== $last) {
                $order[] = $now;
            }
            $last = $now;
        }

        self::assertSame(['cart', 'machine', 'cart'], array_slice($order, 0, 3));
    }

    // ─── Switched colliders and groups ────────────────────────────────────

    /** A bridge deck (shown when open) between x 90 and 96 at deck height 6.55, and the bar that blocks it while closed. */
    private function bridge(): void
    {
        $this->part(
            'deck',
            new StagedPart(countKeys: ['crates', 'cart'], minCount: 1, group: 'bridge'),
            false,
            new Transform3D(position: new Vec3(93.0, 6.4, -11.0)),
            new Vec3(6.0, 0.3, 1.4),
        );
        $this->part(
            'bar',
            new StagedPart(countKeys: ['crates', 'cart'], minCount: 1, shownWhenOn: false, group: 'bridge'),
            true,
            new Transform3D(position: new Vec3(96.2, 7.1, -11.0)),
            new Vec3(0.1, 1.1, 1.4),
        );
    }

    private function assertBridge(bool $open): void
    {
        self::assertSame($open, $this->mesh['deck']->visible);
        self::assertSame(!$open, $this->box['deck']->isTrigger);
        self::assertSame(!$open, $this->mesh['bar']->visible);
        self::assertSame($open, $this->box['bar']->isTrigger);
    }

    public function testAGroupOpensWithItsColliderAfterTheHoldEnds(): void
    {
        $this->bridge();
        $this->tick();
        $this->hold = true;
        $this->solve('crates');
        $this->tick();
        $this->assertBridge(false);

        $this->hold = false;
        $this->tick();
        $this->assertBridge(true);
    }

    public function testAGroupWaitsWhileThePlayerIsInTheWayAndSwitchesWhole(): void
    {
        $this->bridge();
        $this->tick();
        // Inside the volume the deck would fill, away from the bar.
        $this->player->position = new Vec3(91.0, 6.4, -11.0);
        $this->solve('crates');
        $this->tick(1.0);
        $this->assertBridge(false);
        $this->tick(10.0); // long after the demonstration ended
        $this->assertBridge(false);

        // Under the bridge on the ground is not in the way.
        $this->player->position = new Vec3(91.0, 2.65, -11.0);
        $this->tick();
        $this->assertBridge(true);
    }

    public function testThePlayerStandingOnABarKeepsItsGroup(): void
    {
        $this->bridge();
        $this->tick();
        $this->player->position = new Vec3(96.2, 8.55, -11.0); // feet on top of the bar
        $this->solve('crates');
        $this->tick(1.0);

        $this->assertBridge(false);
    }

    public function testTheGroundEntityOfAMeshColliderKeepsItsPart(): void
    {
        $this->tick();
        $entity = $this->world->createEntity();
        $mesh = new MeshRenderer('box', 'test', visible: false);
        $collider = new MeshCollider3D('box', isTrigger: true);
        $entity->attach(new StagedPart('crates', shownWhenOn: false))->attach($mesh)->attach($collider);
        $this->tick();
        self::assertTrue($mesh->visible);
        self::assertFalse($collider->isTrigger);

        $this->controller->isGrounded = true;
        $this->controller->groundEntityId = $entity->id;
        $this->solve('crates');
        $this->tick(1.0);
        self::assertTrue($mesh->visible);
        self::assertFalse($collider->isTrigger);

        $this->controller->isGrounded = false;
        $this->controller->groundEntityId = null;
        $this->tick();
        self::assertFalse($mesh->visible);
        self::assertTrue($collider->isTrigger);
    }

    public function testAPartMayKeepItsTriggerVolume(): void
    {
        $this->part('sensor', new StagedPart('crates', switchCollider: false), false, new Transform3D(), new Vec3(1.0, 1.0, 1.0));
        $this->box['sensor']->isTrigger = true;
        $this->reach('crates');
        $this->tick();

        self::assertTrue($this->mesh['sensor']->visible);
        self::assertTrue($this->box['sensor']->isTrigger);
    }

    public function testATurnedBoxIsMeasuredInItsOwnAxes(): void
    {
        $turn = Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), M_PI_4);
        $this->part('turned', new StagedPart('crates'), false, new Transform3D(position: new Vec3(90.0, 6.4, 0.0), rotation: $turn), new Vec3(10.0, 0.3, 1.0));
        $this->tick();
        // Inside the turned box's world AABB, but two metres beside the box itself.
        $this->player->position = new Vec3(92.0, 6.4, 1.0);
        $this->solve('crates');
        $this->tick();

        self::assertTrue($this->mesh['turned']->visible);
    }

    public function testCountedPartsNeedTheCountInAnyOrder(): void
    {
        foreach ([1, 2, 3] as $need) {
            $this->part("plank_$need", new StagedPart(countKeys: ['crates', 'cart', 'steps'], minCount: $need));
        }
        $this->tick();
        self::assertSame([], $this->visible('plank_%d', 1, 3));
        $this->reach('steps', 'machine');
        $this->tick();
        self::assertSame([1], $this->visible('plank_%d', 1, 3), 'a key outside the set does not count');
        $this->reach('crates');
        $this->tick();
        self::assertSame([1, 2], $this->visible('plank_%d', 1, 3));
        $this->reach('cart');
        $this->tick();
        self::assertSame([1, 2, 3], $this->visible('plank_%d', 1, 3));
    }

    public function testAKeyAndACountMustBothHold(): void
    {
        $this->part('both', new StagedPart('steps', countKeys: ['crates', 'cart'], minCount: 2));
        $this->reach('steps', 'crates');
        $this->tick();
        self::assertFalse($this->mesh['both']->visible);
        $this->reach('cart');
        $this->tick();

        self::assertTrue($this->mesh['both']->visible);
    }

    public function testTheSettledLookCanBeDeclared(): void
    {
        $this->part('spark', new StagedPart('crates', onAt: 1.0, settledShown: false));
        $this->tick();
        $this->solve('crates');
        $this->tick(2.0);
        self::assertTrue($this->mesh['spark']->visible);
        $this->tick(8.0);

        self::assertFalse($this->mesh['spark']->visible);
    }

    public function testARestoredStateAppliesUnderThePlayerBeforeARestoreIsAnnounced(): void
    {
        $this->bridge();
        $this->tick();
        $this->player->position = new Vec3(91.0, 6.4, -11.0);
        $this->reach('crates');
        $this->tick();

        $this->assertBridge(true);
    }

    public function testARestoreSwitchesEvenUnderThePlayer(): void
    {
        $this->bridge();
        $this->tick();
        $this->player->position = new Vec3(91.0, 6.4, -11.0);
        $this->reach('crates');
        $this->system->restore();
        $this->tick();

        $this->assertBridge(true);
    }

    public function testRevertedProgressSwitchesUnderThePlayer(): void
    {
        $this->bridge();
        $this->reach('crates');
        $this->tick();
        $this->player->position = new Vec3(96.2, 7.1, -11.0);
        $this->reached = [];
        $this->tick();

        $this->assertBridge(false);
    }

    public function testARestoreElsewhereDoesNotFlipAHeldGroup(): void
    {
        $this->bridge();
        $this->tick();
        $this->player->position = new Vec3(91.0, 6.4, -11.0);
        $this->solve('crates');
        $this->tick();
        // Progress of an unrelated key arrives silently, e.g. a developer's jump.
        $this->reach('steps');
        $this->tick();

        $this->assertBridge(false);
    }

    public function testARestoreElsewhereReleasesAHeldGroupWhenAsked(): void
    {
        $this->system->releaseAllOnSilentChange = true;
        $this->bridge();
        $this->tick();
        $this->player->position = new Vec3(91.0, 6.4, -11.0);
        $this->solve('crates');
        $this->tick();
        $this->assertBridge(false);
        $this->reach('steps');
        $this->tick();

        $this->assertBridge(true);
    }

    public function testProgressTakenBackElsewhereKeepsAHeldGroup(): void
    {
        $this->bridge();
        $this->reach('steps');
        $this->tick();
        $this->player->position = new Vec3(91.0, 6.4, -11.0);
        $this->solve('crates');
        $this->tick();
        unset($this->reached['steps']);
        $this->tick();

        $this->assertBridge(false);
    }

    public function testProgressTakenBackElsewhereReleasesAHeldGroupWhenAsked(): void
    {
        $this->system->releaseAllOnSilentChange = true;
        $this->bridge();
        $this->reach('steps');
        $this->tick();
        $this->player->position = new Vec3(91.0, 6.4, -11.0);
        $this->solve('crates');
        $this->tick();
        unset($this->reached['steps']);
        $this->tick();

        $this->assertBridge(true);
    }

    /** The switched collider is what the engine's physics honours: a closed deck lets the player fall, an open one carries. */
    public function testThePhysicsFollowsTheSwitchedCollider(): void
    {
        $this->bridge();
        $transforms = new Transform3DSystem();
        $physics = new Physics3DSystem(groundPlaneY: 0.0);
        $run = function (float $seconds) use ($transforms, $physics): float {
            $this->player->position = new Vec3(92.0, 8.0, -11.0);
            $this->controller->velocity = new Vec3(0.0, 0.0, 0.0);
            $this->controller->isGrounded = false;
            for ($t = 0.0; $t < $seconds; $t += 1.0 / 60.0) {
                $transforms->update($this->world, 1.0 / 60.0);
                $physics->update($this->world, 1.0 / 60.0);
            }

            return $this->player->position->y;
        };

        $this->tick();
        self::assertLessThan(3.0, $run(2.0), 'closed: falls to the ground');

        $this->player->position = new Vec3(75.0, 2.65, 0.0);
        $this->reach('crates');
        $this->tick();
        self::assertEqualsWithDelta(6.55 + 0.9, $run(2.0), 0.05, 'open: stands on the deck');
    }

    // ─── Movers ───────────────────────────────────────────────────────────

    public function testAMoverTurnsAndKeepsItsAuthoredPoseAsRest(): void
    {
        $quarter = Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), M_PI_2);
        $transform = new Transform3D(position: new Vec3(75.0, 1.0, 0.0));
        $this->world->createEntity()->attach($transform)->attach(new StagedMover('door', endRotation: $quarter, delay: 0.5, duration: 1.0));
        $this->tick();
        $this->solve('door');
        $this->tick(); // time 0
        $this->tick(1.0); // half way through the turn

        self::assertTrue($transform->rotation->equals(Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), M_PI_4), 1e-4));
        self::assertEqualsWithDelta(75.0, $transform->position->x, 1e-9);
        $this->tick(2.0);
        self::assertTrue($transform->rotation->equals($quarter));

        // A rebuilt index must not take the written pose for the authored one.
        $this->system->invalidate();
        $this->reached = [];
        $this->tick();
        self::assertTrue($transform->rotation->equals(Quaternion::identity()));
    }

    public function testSettledMoversAreOnlyWrittenWhenSomethingChanges(): void
    {
        $this->reach('cart');
        $this->player->position = new Vec3(40.0, 2.65, 0.0);
        $this->tick();
        $position = $this->mover['cart']->position;
        $this->tick(1.0);

        self::assertSame($position, $this->mover['cart']->position);
    }

    // ─── Index ────────────────────────────────────────────────────────────

    public function testAWorldWithoutStagedComponentsCostsNothing(): void
    {
        $world = new World();
        $asked = 0;
        $system = new StagedSceneSystem(
            progress: function () use (&$asked): bool {
                $asked++;

                return false;
            },
            player: function () use (&$asked): ?int {
                $asked++;

                return null;
            },
        );
        $world->createEntity()->attach(new MeshRenderer('box', 'test'))->attach(new Transform3D());
        for ($i = 0; $i < 10; $i++) {
            $system->update($world, self::STEP);
        }

        self::assertSame(0, $asked);
    }

    public function testEveryKeyIsAskedOncePerUpdate(): void
    {
        $this->tick();
        $this->asked = 0;
        $this->tick();

        self::assertSame(4, $this->asked);
    }

    public function testComponentsAttachedLaterAreFound(): void
    {
        $this->tick();
        $entity = $this->world->createEntity();
        $entity->attach(new StagedPart('crates', shownWhenOn: false));
        $this->tick();
        // The renderer and collider arrive after the part.
        $mesh = new MeshRenderer('box', 'test', visible: false);
        $box = new BoxCollider3D(size: new Vec3(1.0, 1.0, 1.0), isTrigger: true);
        $entity->attach($mesh)->attach($box);
        $this->tick();

        self::assertTrue($mesh->visible);
        self::assertFalse($box->isTrigger);
    }

    public function testAnAreaThatAppearsLaterAppliesAtOnceWithoutFlippingAHeldGroup(): void
    {
        $this->bridge();
        $this->tick();
        $this->player->position = new Vec3(91.0, 6.4, -11.0);
        $this->solve('crates');
        $this->tick();
        $this->assertBridge(false);

        $this->part('late_wall', new StagedPart('crates', shownWhenOn: false), true, new Transform3D(position: new Vec3(91.0, 6.4, -11.0)), new Vec3(1.0, 1.0, 1.0));
        $this->tick();

        self::assertFalse($this->mesh['late_wall']->visible, 'a new part has nothing to protect');
        $this->assertBridge(false);
    }

    public function testADormantAreaIsLeftAloneAndCatchesUpOnWaking(): void
    {
        $this->tick();
        $this->world->setEntityDormant($this->ids['lid'], true);
        $this->reach('crates');
        $this->tick();
        self::assertTrue($this->mesh['lid']->visible);

        $this->world->setEntityDormant($this->ids['lid'], false);
        $this->tick();
        self::assertFalse($this->mesh['lid']->visible);
    }

    public function testOnlyStagedEntitiesGoingToSleepRebuildTheIndex(): void
    {
        $other = $this->world->createEntity();
        $other->attach(new Transform3D());
        $this->tick();
        $bound = $this->machine->bindings;

        $this->world->setEntityDormant($other->id, true);
        $this->tick();
        $this->world->setEntityDormant($other->id, false);
        $this->tick();
        self::assertSame($bound, $this->machine->bindings);

        $this->world->setEntityDormant($this->ids['lid'], true);
        $this->tick();
        self::assertSame($bound + 1, $this->machine->bindings);
    }

    public function testDestroyedPartsLeaveTheIndex(): void
    {
        $this->tick();
        $this->world->destroyEntity($this->ids['lid']);
        $this->reach('crates');
        $this->tick();

        self::assertTrue($this->mesh['lid']->visible);
        self::assertSame([10], $this->visible('count_%d', 1, 10));
    }

    public function testANamedPlayerIsUsedInsteadOfTheFirstCharacter(): void
    {
        $other = $this->world->createEntity();
        $other->attach(new Transform3D(position: new Vec3(0.0, 0.0, 0.0)));
        $system = new StagedSceneSystem(
            progress: fn (string $key): bool => isset($this->reached[$key]),
            player: static fn (): int => $other->id,
        );
        $system->update($this->world, self::STEP);
        $this->reach('crates');
        $system->completed('crates');
        $system->update($this->world, self::STEP);

        self::assertNull($system->demonstrating(), 'the named player is far away');
    }

    // ─── Helpers ──────────────────────────────────────────────────────────

    /** @return list<float> when the cart is beside each marker, seconds into its demonstration */
    private function visits(): array
    {
        $times = [];
        $time = self::CART_LEAD;
        $z = 7.0;
        foreach (self::MARKERS as $marker) {
            $time += ($marker - $z) / self::CART_SPEED;
            $times[] = $time;
            $time += self::CART_PAUSE;
            $z = $marker;
        }

        return $times;
    }

    private function cartMover(): StagedMover
    {
        $waypoints = [];
        foreach ($this->visits() as $i => $at) {
            $beside = new Vec3(76.6, 2.0, self::MARKERS[$i]);
            $waypoints[] = StagedMover::waypoint($at, $beside);
            $waypoints[] = StagedMover::waypoint($at + self::CART_PAUSE, $beside);
        }

        return new StagedMover(
            'cart',
            rest: new Vec3(76.6, 2.0, 7.0),
            end: new Vec3(76.6, 2.0, 17.0),
            delay: self::CART_LEAD,
            duration: 10.0 / self::CART_SPEED + 3 * self::CART_PAUSE,
            waypoints: $waypoints,
            repeats: true,
            repeatSeconds: 10.0 / self::CART_SPEED,
            repeatPause: self::CART_PAUSE,
        );
    }

    private function part(string $name, StagedPart $part, bool $visible = false, ?Transform3D $at = null, ?Vec3 $size = null): void
    {
        $entity = $this->world->createEntity();
        $this->ids[$name] = $entity->id;
        $this->mesh[$name] = new MeshRenderer('box', 'test', visible: $visible);
        $entity->attach($this->mesh[$name])->attach($part);
        if ($at !== null) {
            $entity->attach($at);
        }
        if ($size !== null) {
            $this->box[$name] = new BoxCollider3D(size: $size, isTrigger: !$visible);
            if ($at === null) {
                $entity->attach(new Transform3D());
            }
            $entity->attach($this->box[$name]);
        }
    }

    private function addMover(string $name, StagedMover $mover): void
    {
        $this->mover[$name] = new Transform3D(position: $mover->rest ?? Vec3::zero());
        $entity = $this->world->createEntity();
        $this->ids[$name] = $entity->id;
        $entity->attach($this->mover[$name])->attach($mover);
    }

    private function tick(float $seconds = self::STEP): void
    {
        for ($t = 0.0; $t < $seconds - 1e-9; $t += self::STEP) {
            $this->system->update($this->world, self::STEP);
        }
    }

    private function reach(string ...$keys): void
    {
        foreach ($keys as $key) {
            $this->reached[$key] = true;
        }
    }

    private function solve(string ...$keys): void
    {
        foreach ($keys as $key) {
            $this->reach($key);
            $this->system->completed($key);
        }
    }

    // ─── Running after the repair ─────────────────────────────────────────

    private function running(): RunningMachine
    {
        $driver = new RunningMachine();
        $this->system->setDriver('machine', $driver);

        return $driver;
    }

    private function armX(): float
    {
        return $this->mover['arm']->position->x - 63.1;
    }

    public function testARunningDriverGetsAClockOnceItsKeyIsSettled(): void
    {
        $driver = $this->running();
        $this->tick();
        self::assertSame(StagedPhase::Rest, $driver->asked[count($driver->asked) - 1][0]);

        $this->reach('machine');
        $this->tick();
        self::assertEqualsWithDelta(0.0, $this->armX(), 1e-6, 'the clock starts at zero');
        self::assertFalse($this->mesh['ring_1']->visible);

        $this->tick(2.0);
        self::assertEqualsWithDelta(2.0, $this->armX(), 1e-6);
        self::assertTrue($this->mesh['ring_1']->visible, 'parts see the running time too');
    }

    public function testTheRunningClockStartsWhenTheDemonstrationEnds(): void
    {
        $driver = $this->running();
        $this->tick();
        $this->solve('machine');
        $this->tick(1.0);
        self::assertSame(StagedPhase::Demonstrating, $driver->asked[count($driver->asked) - 1][0]);

        while ($this->system->demonstrating() !== null) {
            $this->tick();
        }
        self::assertSame(StagedPhase::Running, $driver->asked[count($driver->asked) - 1][0]);
        self::assertEqualsWithDelta(0.0, $driver->asked[count($driver->asked) - 1][1], 1e-6);
    }

    public function testTheRunningClockStandsStillWhilePausedAndFarAway(): void
    {
        $this->running();
        $this->reach('machine');
        $this->tick();
        $this->tick(1.0);

        $this->paused = true;
        $this->tick(3.0);
        self::assertEqualsWithDelta(1.0, $this->armX(), 1e-6);

        $this->paused = false;
        $this->player->position = new Vec3(200.0, 2.65, 0.0);
        $this->tick(3.0);
        self::assertEqualsWithDelta(1.0, $this->armX(), 1e-6, 'it keeps its place and goes on later');

        $this->player->position = new Vec3(75.0, 2.65, 0.0);
        $this->tick(0.5);
        self::assertEqualsWithDelta(1.5, $this->armX(), 1e-6);
    }

    public function testReducedMotionKeepsARunningMachineSettled(): void
    {
        $driver = $this->running();
        $this->reduced = true;
        $this->reach('machine');
        $this->tick(2.0);

        self::assertSame(StagedPhase::Settled, $driver->asked[count($driver->asked) - 1][0]);
        self::assertEqualsWithDelta(18.0, $this->armX(), 1e-6, 'the declared end pose');
        self::assertNull($this->system->runningSeconds('machine'));
    }

    public function testARunningKeyDoesNotTakeTheQuietRepeat(): void
    {
        $this->running();
        $this->reach('machine');
        for ($i = 0; $i < 30; $i++) {
            $this->tick(1.0);
            self::assertNull($this->system->repeating(), 'it moves anyway: nothing to replay');
        }
    }

    public function testLostOrRestoredProgressStartsTheClockAnew(): void
    {
        $this->running();
        $this->reach('machine');
        $this->tick(2.0);
        $this->system->restore();
        $this->tick();
        self::assertEqualsWithDelta(0.0, $this->armX(), 1e-6);

        $this->tick(1.0);
        unset($this->reached['machine']);
        $this->tick();
        self::assertNull($this->system->runningSeconds('machine'));
        self::assertEqualsWithDelta(0.0, $this->armX(), 1e-6);
    }

    // ─── Signals ──────────────────────────────────────────────────────────

    private function signalled(string $key, string $channel = 'run'): Signals
    {
        $signals = new Signals();
        $this->world->createEntity()->attach($signals)->attach(new StagedSignal($key, $channel));

        return $signals;
    }

    public function testASignalIsOnFromTheStartOfTheDemonstration(): void
    {
        $signals = $this->signalled('crates');
        $this->tick();
        self::assertFalse($signals->get('run', true), 'written, not merely absent');

        $this->hold = true;
        $this->solve('crates');
        $this->tick();
        self::assertFalse($signals->get('run'), 'waiting is still the rest state');

        $this->hold = false;
        $this->tick();
        self::assertSame('crates', $this->system->demonstrating());
        self::assertTrue($signals->get('run'));

        $this->tick(10.0);
        self::assertTrue($signals->get('run'));

        unset($this->reached['crates']);
        $this->tick();
        self::assertFalse($signals->get('run'));
    }

    public function testASignalCanSitApartFromItsSignals(): void
    {
        $holder = $this->world->createEntity();
        $this->world->createEntity()->attach(new StagedSignal('crates', 'belt', source: $holder->id));
        $this->reach('crates');
        $this->tick();
        $signals = new Signals();
        $holder->attach($signals);
        $this->tick();

        self::assertTrue($signals->get('belt'), 'signals that arrive later are written too');
    }

    public function testAKeyOnlySignalsUseIsFollowed(): void
    {
        $signals = $this->signalled('pump');
        $this->tick();
        $this->solve('pump');
        $this->tick(0.2);

        self::assertTrue($signals->get('run'));
        self::assertTrue($this->system->isSettled('pump'), 'nothing to demonstrate');
    }

    /** @return list<int> indices of the visible parts named by the pattern */
    private function visible(string $format, int $from, int $to): array
    {
        $out = [];
        for ($i = $from; $i <= $to; $i++) {
            if ($this->mesh[sprintf($format, $i)]->visible) {
                $out[] = $i;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $lines
     * @param list<string> $order
     * @return list<string>
     */
    private function sorted(array $lines, array $order): array
    {
        usort($lines, static fn (string $a, string $b): int => array_search(explode(' ', $a)[1], $order, true) <=> array_search(explode(' ', $b)[1], $order, true));

        return $lines;
    }

    private function assertRestState(): void
    {
        self::assertSame([], $this->visible('crate_%d', 0, 9));
        self::assertSame([], $this->visible('count_%d', 1, 10));
        self::assertTrue($this->mesh['lid']->visible);
        self::assertSame([0, 1, 2], $this->visible('down_%d', 0, 2));
        self::assertSame([], $this->visible('up_%d', 0, 2));
        self::assertSame([], $this->visible('mark_%d', 1, 6));
        self::assertSame([], $this->visible('ring_%d', 1, 3));
        self::assertFalse($this->mesh['flag']->visible);
        self::assertTrue($this->mesh['crates_off']->visible);
        self::assertFalse($this->mesh['crates_on']->visible);
        self::assertEqualsWithDelta(7.0, $this->mover['cart']->position->z, 1e-6);
        self::assertEqualsWithDelta(63.1, $this->mover['arm']->position->x, 1e-6);
    }

    private function assertEndState(): void
    {
        self::assertSame(range(0, 9), $this->visible('crate_%d', 0, 9));
        self::assertSame([10], $this->visible('count_%d', 1, 10));
        self::assertFalse($this->mesh['lid']->visible);
        self::assertSame([], $this->visible('down_%d', 0, 2));
        self::assertSame([0, 1, 2], $this->visible('up_%d', 0, 2));
        self::assertSame([2, 4, 6], $this->visible('mark_%d', 1, 6));
        self::assertSame([1, 2, 3], $this->visible('ring_%d', 1, 3));
        self::assertTrue($this->mesh['flag']->visible);
        self::assertFalse($this->mesh['machine_off']->visible);
        self::assertTrue($this->mesh['machine_on']->visible);
        self::assertEqualsWithDelta(17.0, $this->mover['cart']->position->z, 1e-6);
        self::assertEqualsWithDelta(81.1, $this->mover['arm']->position->x, 1e-6);
        self::assertEqualsWithDelta(2.2, $this->mover['arm']->position->y, 1e-6);
    }
}

/** A machine whose "program" is a final turn: it travels for two seconds with a hop and clears three rings on the way. */
/** A machine that goes on running once repaired: its mover stands at x = the running time. */
final class RunningMachine extends StagedDriver
{
    /** @var list<array{StagedPhase, float}> */
    public array $asked = [];

    public function runs(string $key): bool
    {
        return $key === 'machine';
    }

    public function duration(string $key): ?float
    {
        return 2.5;
    }

    public function repeatDuration(string $key): ?float
    {
        return null;
    }

    public function shown(int $entityId, StagedPart $part, StagedPhase $phase, float $time): ?bool
    {
        return $phase === StagedPhase::Running ? $time >= 1.0 : null;
    }

    public function pose(int $entityId, StagedMover $mover, Vec3 $rest, Quaternion $restRotation, StagedPhase $phase, float $time): ?StagedPose
    {
        $this->asked[] = [$phase, $time];

        return $phase === StagedPhase::Running ? new StagedPose($rest->add(new Vec3($time, 0.0, 0.0)), $restRotation) : null;
    }
}

final class WorkshopMachine extends StagedDriver
{
    public float $turn = 0.0;
    /** @var list<int> */
    public array $boundParts = [];
    /** @var list<int> */
    public array $boundMovers = [];
    public int $bindings = 0;

    public function bind(array $parts, array $movers): void
    {
        $this->bindings++;
        $this->boundParts = array_keys($parts);
        $this->boundMovers = array_keys($movers);
    }

    public function duration(string $key): ?float
    {
        return 2.5;
    }

    public function shown(int $entityId, StagedPart $part, StagedPhase $phase, float $time): ?bool
    {
        return $phase === StagedPhase::Demonstrating ? $time >= 0.6 * (int) $part->tag : null;
    }

    public function pose(int $entityId, StagedMover $mover, Vec3 $rest, Quaternion $restRotation, StagedPhase $phase, float $time): ?StagedPose
    {
        if ($phase === StagedPhase::Rest) {
            return null;
        }
        $u = $phase === StagedPhase::Settled ? 1.0 : min(1.0, $time / 2.0);
        $travel = ($mover->end ?? $rest)->sub($rest);
        $position = $rest->add($travel->mul($u))->add(new Vec3(0.0, sin(M_PI * $u) * 1.2, 0.0));

        return new StagedPose($position, Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), $this->turn * $u)->multiply($restRotation));
    }
}
