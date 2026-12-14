<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPolygon\Component\BodyType;
use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\GateActivator;
use PHPolygon\Component\Health;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\RigidBody3D;
use PHPolygon\Component\RollerShutter;
use PHPolygon\Component\RollerShutterObstruction;
use PHPolygon\Component\RollerShutterSides;
use PHPolygon\Component\RollerShutterState;
use PHPolygon\Component\ShooterGameState;
use PHPolygon\Component\Signals;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\RollerShutterCrushed;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Physics\Raycaster3D;
use PHPolygon\Prefab\Door\DoorBuilder;
use PHPolygon\Prefab\Door\DoorMaterials;
use PHPolygon\Prefab\Door\RollerShutterBuilder;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\Scene\SceneFrame;
use PHPolygon\System\Physics3DSystem;
use PHPolygon\System\RollerShutterSystem;

/**
 * A 4 m x 3 m gate, everything said in the gate's own frame (x along the opening,
 * z through it), so every scenario runs on the world axes and turned by 18 degrees.
 */
final class RollerShutterSystemTest extends TestCase
{
    private const float DT = 1.0 / 60.0;
    private const float WIDTH = 4.0;
    private const float HEIGHT = 3.0;
    private const float TALL = 1.8;
    private const float RADIUS = 0.3;

    private World $world;
    private SceneFrame $frame;
    private RollerShutter $shutter;
    private Transform3D $curtain;
    private int $gateId;

    /** @return iterable<string, array{float}> */
    public static function yaws(): iterable
    {
        yield 'on the world axes' => [0.0];
        yield 'turned 18 degrees' => [deg2rad(18.0)];
        yield 'turned -108 degrees' => [deg2rad(-108.0)];
    }

    private function gate(float $yaw = 0.0, ?RollerShutterBuilder $builder = null, ?RollerShutterSystem $system = null): void
    {
        $this->world = new World();
        $this->world->addSystem($system ?? new RollerShutterSystem());
        $this->world->addSystem(new Physics3DSystem());
        $this->frame = new SceneFrame(new Vec3(10.0, 0.0, -7.0), $yaw);

        $builder ??= DoorBuilder::rollerShutter(self::WIDTH, self::HEIGHT, openSpeed: 1.5, approachRadius: 2.0);
        $scene = new SceneBuilder();
        $builder->withPrefix('Hall')->build(
            $scene,
            $this->frame->point(new Vec3(0.0, self::HEIGHT / 2.0, 0.0)),
            Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), $yaw),
            new DoorMaterials(panel: 'slats', frame: 'casing'),
        );
        $ids = $scene->materialize($this->world);
        $this->gateId = $ids['Hall_Shutter'];
        $this->shutter = $this->world->getComponent($this->gateId, RollerShutter::class);
        $this->curtain = $this->world->getComponent($this->gateId, Transform3D::class);
    }

    private function character(float $x, float $z): Transform3D
    {
        $transform = new Transform3D(position: $this->frame->point(new Vec3($x, self::TALL / 2.0, $z)));
        $controller = new CharacterController3D(height: self::TALL, radius: self::RADIUS);
        $controller->isGrounded = true;
        $this->world->createEntity()->attach($transform)->attach($controller);

        return $transform;
    }

    private function carrier(float $x, float $z, GateActivator $activator = new GateActivator(), float $yaw = 0.0): Transform3D
    {
        $transform = new Transform3D(
            position: $this->frame->point(new Vec3($x, $activator->height / 2.0, $z)),
            rotation: Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), $this->frame->yaw($yaw)),
        );
        $this->world->createEntity()->attach($transform)->attach($activator);

        return $transform;
    }

    private function run_(float $seconds): void
    {
        for ($i = 0, $n = (int) round($seconds / self::DT); $i < $n; $i++) {
            $this->world->update(self::DT);
        }
    }

    /** Walk a body along the gate's z axis, the way game code moves a character. */
    private function walk(Transform3D $body, float $metresPerSecond, float $seconds): void
    {
        $step = $this->frame->direction(new Vec3(0.0, 0.0, $metresPerSecond * self::DT));
        for ($i = 0, $n = (int) round($seconds / self::DT); $i < $n; $i++) {
            $body->position = $body->position->add($step);
            $this->world->update(self::DT);
        }
    }

    private function moveTo(Transform3D $body, float $x, float $z): void
    {
        $body->position = $this->frame->point(new Vec3($x, $body->position->y, $z));
    }

    private function local(Transform3D $body): Vec3
    {
        return $this->frame->toLocal($body->position);
    }

    /** Is a level line through the gate at this height blocked? */
    private function blockedAt(float $height, float $x = 0.0): bool
    {
        return (new Raycaster3D())->segmentBlocked(
            $this->world,
            $this->frame->point(new Vec3($x, $height, -1.0)),
            $this->frame->point(new Vec3($x, $height, 1.0)),
        );
    }

    // ─── State machine ───────────────────────────────────────────────────

    public function testItOpensAtItsSpeedStaysAndCloses(): void
    {
        $this->gate();
        $this->run_(0.5);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
        self::assertSame(0.0, $this->shutter->lift);

        $this->shutter->hold();
        $this->run_(1.0);
        self::assertSame(RollerShutterState::Opening, $this->shutter->state);
        self::assertEqualsWithDelta(1.5, $this->shutter->lift, 1e-9);
        self::assertEqualsWithDelta(0.5, $this->shutter->openFraction(), 1e-9);
        $this->run_(1.5);
        self::assertSame(RollerShutterState::Open, $this->shutter->state);
        self::assertSame(self::HEIGHT, $this->shutter->lift);

        $this->shutter->release();
        $this->run_(1.4);
        self::assertSame(RollerShutterState::Open, $this->shutter->state, 'within the close delay');
        $this->run_(0.6);
        self::assertSame(RollerShutterState::Closing, $this->shutter->state);
        $this->run_(3.0);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
        self::assertSame(0.0, $this->shutter->lift);
    }

    public function testClosingHasItsOwnSpeed(): void
    {
        $this->gate(builder: DoorBuilder::rollerShutter(self::WIDTH, self::HEIGHT, openSpeed: 3.0, closeSpeed: 0.5)
            ->configure(static function (RollerShutter $s): void {
                $s->closeDelay = 0.0;
            }));
        $this->shutter->hold();
        $this->run_(1.1);
        self::assertSame(self::HEIGHT, $this->shutter->lift);
        $this->shutter->release();
        $this->run_(2.0);
        self::assertEqualsWithDelta(2.0, $this->shutter->lift, 1e-9);
    }

    public function testARestingOpenGateStartsOpenAndClosesWhenTheGameSaysSo(): void
    {
        $this->gate(builder: DoorBuilder::rollerShutter(self::WIDTH, self::HEIGHT, openSpeed: 1.5, restOpen: true));
        $this->run_(1.0);
        self::assertSame(RollerShutterState::Open, $this->shutter->state);
        self::assertFalse($this->blockedAt(1.0));
        self::assertFalse($this->world->getComponent($this->gateId, MeshRenderer::class)->visible);

        $this->shutter->restOpen = false;
        $this->run_(2.5);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
        self::assertTrue($this->blockedAt(1.0));
        self::assertTrue($this->world->getComponent($this->gateId, MeshRenderer::class)->visible);
    }

    // ─── Approach ────────────────────────────────────────────────────────

    #[DataProvider('yaws')]
    public function testABodyOpensItFromEitherSide(float $yaw): void
    {
        foreach ([-1.0, 1.0] as $side) {
            $this->gate($yaw);
            $player = $this->character(0.5, $side * 4.0);
            $this->run_(0.2);
            self::assertSame(0.0, $this->shutter->lift, "far away, side {$side}");

            $this->moveTo($player, 0.5, $side * 1.9);
            $this->run_(0.5);
            self::assertGreaterThan(0.0, $this->shutter->lift, "near, side {$side}");
        }
    }

    public function testTheRadiusReachesAroundTheEndsOfTheOpening(): void
    {
        $this->gate();
        $body = $this->character(5.0, 1.8);   // 2.7 m beside the edge, 1.5 m off the plane
        $this->run_(0.2);
        self::assertSame(0.0, $this->shutter->lift);
        $this->moveTo($body, 3.5, 1.0);
        $this->run_(0.2);
        self::assertGreaterThan(0.0, $this->shutter->lift);
    }

    public function testABodyOnAFloorAboveDoesNotCount(): void
    {
        $this->gate();
        $upstairs = $this->carrier(0.0, 0.5);
        $upstairs->position = $upstairs->position->add(new Vec3(0.0, self::HEIGHT + 0.2, 0.0));
        $this->run_(0.5);
        self::assertSame(0.0, $this->shutter->lift);
    }

    public function testTheGameSaysWhoOpensIt(): void
    {
        $this->gate(builder: DoorBuilder::rollerShutter(self::WIDTH, self::HEIGHT)
            ->configure(static function (RollerShutter $s): void {
                $s->openForCharacters = false;
                $s->openForGroups = ['freight'];
            }));
        $this->character(-1.0, 1.0);
        $this->carrier(1.0, 1.0, new GateActivator(group: 'visitor'));
        $this->carrier(1.5, -1.0, new GateActivator(group: 'freight', opens: false));
        $this->run_(0.5);
        self::assertSame(0.0, $this->shutter->lift);

        $this->carrier(0.0, -1.0, new GateActivator(group: 'freight'));
        $this->run_(0.5);
        self::assertGreaterThan(0.0, $this->shutter->lift);
    }

    public function testACharacterWithAnActivatorOpensByTheActivatorAlone(): void
    {
        $this->gate();
        $this->character(0.0, 1.0);
        foreach ($this->world->query(CharacterController3D::class) as $entity) {
            $entity->attach(new GateActivator(opens: false));
        }
        $this->run_(0.5);
        self::assertSame(0.0, $this->shutter->lift);
    }

    public function testTouchingTheCurtainOpensItHoweverSmallTheRadius(): void
    {
        $this->gate(builder: DoorBuilder::rollerShutter(self::WIDTH, self::HEIGHT, approachRadius: 0.0)
            ->configure(static function (RollerShutter $s): void {
                $s->clearance = 0.0;
            }));
        $player = $this->character(0.0, -1.5);
        $this->walk($player, 2.0, 1.0);
        self::assertGreaterThan(0.0, $this->shutter->lift, 'nobody is locked in');
    }

    // ─── Held open ───────────────────────────────────────────────────────

    public function testTheSignalHoldsItOpen(): void
    {
        $this->gate();
        $signals = $this->world->getComponent($this->gateId, Signals::class);
        $signals->set('open', true);
        $this->run_(10.0);
        self::assertSame(RollerShutterState::Open, $this->shutter->state);
        $signals->set('open', false);
        $this->run_(6.0);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
    }

    public function testEveryReasonHasToBeReleased(): void
    {
        $this->gate();
        $this->shutter->hold('carrier 1');
        $this->shutter->hold('carrier 2');
        $this->shutter->hold('carrier 2');
        $this->run_(3.0);
        $this->shutter->release('carrier 2');
        $this->run_(3.0);
        self::assertTrue($this->shutter->isHeld());
        self::assertSame(RollerShutterState::Open, $this->shutter->state);
        $this->shutter->release('carrier 1');
        $this->run_(6.0);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
    }

    // ─── Never closes onto anything ──────────────────────────────────────

    /** Opens the gate, lets it close half way. */
    private function halfClosed(): void
    {
        $this->shutter->hold();
        $this->run_(2.5);
        $this->shutter->release();
        $this->run_(2.5);
        self::assertSame(RollerShutterState::Closing, $this->shutter->state);
        self::assertGreaterThan(1.0, $this->shutter->lift);
    }

    #[DataProvider('yaws')]
    public function testSomethingEnteringTheGatewaySendsItUpAgain(float $yaw): void
    {
        $this->gate($yaw);
        $this->halfClosed();
        $lift = $this->shutter->lift;

        // Does not open gates, is only in the way.
        $crate = $this->carrier(1.0, 0.0, new GateActivator(opens: false));
        $this->world->update(self::DT);
        self::assertGreaterThan($lift, $this->shutter->lift, 'up in the same tick');
        self::assertSame(RollerShutterState::Opening, $this->shutter->state);
        $this->run_(20.0);
        self::assertSame(RollerShutterState::Open, $this->shutter->state, 'stays open while it stands there');

        $this->moveTo($crate, 1.0, 3.0);
        $this->run_(6.0);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
    }

    public function testABodyInTheGatewayKeepsItFromStartingToClose(): void
    {
        $this->gate();
        $this->shutter->hold();
        $this->run_(2.5);
        $player = $this->character(0.0, 0.3);
        $before = $player->position;
        $this->shutter->release();
        for ($i = 0; $i < 600; $i++) {
            $this->world->update(self::DT);
            self::assertSame(self::HEIGHT, $this->shutter->lift);
        }
        self::assertEqualsWithDelta($before->x, $player->position->x, 1e-9, 'not pushed');
        self::assertEqualsWithDelta($before->z, $player->position->z, 1e-9, 'not pushed');
    }

    public function testADynamicBodyIsNotCrushed(): void
    {
        $this->gate();
        $this->halfClosed();
        $this->world->createEntity()
            ->attach(new Transform3D(position: $this->frame->point(new Vec3(-1.0, 0.25, 0.0))))
            ->attach(new BoxCollider3D(size: new Vec3(0.5, 0.5, 0.5), isStatic: false))
            ->attach(new RigidBody3D(bodyType: BodyType::Dynamic));
        $this->run_(5.0);
        self::assertSame(RollerShutterState::Open, $this->shutter->state);
    }

    #[DataProvider('yaws')]
    public function testALongCarrierCountsWithItsWholeLength(float $yaw): void
    {
        $this->gate($yaw);
        $this->halfClosed();
        $lift = $this->shutter->lift;
        // 4 m long along the passage, centre 2 m off the plane: its end is still in the gateway.
        $truck = $this->carrier(0.0, 2.2, new GateActivator(width: 1.5, height: 1.5, depth: 4.0, opens: false));
        $this->world->update(self::DT);
        self::assertGreaterThan($lift, $this->shutter->lift);

        // Turned across the passage it reaches nothing.
        $truck->rotation = Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), $this->frame->yaw(M_PI / 2.0));
        $this->run_(8.0);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
    }

    // ─── Collision follows the curtain ───────────────────────────────────

    #[DataProvider('yaws')]
    public function testExactlyTheClosedPartBlocks(float $yaw): void
    {
        $this->gate($yaw);
        $this->run_(0.1);
        self::assertTrue($this->blockedAt(0.05));
        self::assertTrue($this->blockedAt(2.95));
        self::assertTrue($this->blockedAt(1.0, 1.9));
        self::assertFalse($this->blockedAt(1.0, 2.1), 'beside the opening');
        self::assertFalse($this->blockedAt(3.05), 'above the opening');

        $this->shutter->hold();
        $this->run_(1.0);   // bottom edge at 1.5 m
        self::assertFalse($this->blockedAt(1.45));
        self::assertTrue($this->blockedAt(1.55));
        self::assertTrue($this->blockedAt(2.95));

        $this->run_(2.0);
        foreach ([0.05, 1.5, 2.95] as $height) {
            self::assertFalse($this->blockedAt($height), "open, at {$height}");
        }
    }

    /** A gate characters do not open, so they can be walked against it. */
    private function deafGate(float $yaw): void
    {
        $this->gate($yaw, DoorBuilder::rollerShutter(self::WIDTH, self::HEIGHT, openSpeed: 1.0)
            ->configure(static function (RollerShutter $s): void {
                $s->openForCharacters = false;
                $s->clearance = 0.0;
            }));
    }

    #[DataProvider('yaws')]
    public function testAWalkerIsStoppedByTheClosedAndByTheHalfOpenCurtain(float $yaw): void
    {
        $this->deafGate($yaw);
        $this->run_(0.1);
        $player = $this->character(0.5, -1.5);
        $this->walk($player, 2.0, 1.5);
        self::assertLessThan(-self::RADIUS + 0.05, $this->local($player)->z, 'closed');
        self::assertEqualsWithDelta(self::TALL / 2.0, $player->position->y, 0.01, 'not lifted');

        foreach ([0.2, 1.2, 1.7] as $bottom) {
            $this->moveTo($player, 0.5, -1.5);
            // Raise the bottom edge to $bottom and stop the motor there.
            $this->shutter->openSpeed = 1.0;
            $this->shutter->hold();
            $this->run_($bottom - $this->shutter->lift);
            $this->shutter->openSpeed = 0.0;
            self::assertEqualsWithDelta($bottom, $this->shutter->lift, 1e-9);
            $this->walk($player, 2.0, 1.5);
            self::assertLessThan(0.0, $this->local($player)->z, "bottom edge at {$bottom}");
        }
    }

    #[DataProvider('yaws')]
    public function testAWalkerPassesUnderACurtainAboveTheHead(float $yaw): void
    {
        $this->deafGate($yaw);
        $this->shutter->hold();
        $this->run_(2.0);   // bottom edge at 2 m, above the 1.8 m walker
        $this->shutter->openSpeed = 0.0;
        $player = $this->character(0.5, -1.5);
        $this->walk($player, 2.0, 1.5);
        self::assertEqualsWithDelta(1.5, $this->local($player)->z, 0.01);
    }

    #[DataProvider('yaws')]
    public function testAPlayerWalksUpAndThroughFromEitherSide(float $yaw): void
    {
        foreach ([-1.0, 1.0] as $side) {
            $this->gate($yaw, DoorBuilder::rollerShutter(self::WIDTH, self::HEIGHT, openSpeed: 3.0, approachRadius: 4.0));
            $this->run_(0.1);
            $player = $this->character(0.5, $side * 4.0);
            $this->walk($player, -$side * 2.0, 4.0);
            self::assertEqualsWithDelta(-$side * 4.0, $this->local($player)->z, 0.01, "side {$side}");
            self::assertEqualsWithDelta(0.5, $this->local($player)->x, 0.01, 'not deflected');
        }
    }

    public function testAYawedCurtainIsAsThinAsItLooks(): void
    {
        $this->deafGate(deg2rad(18.0));
        $this->run_(0.1);
        // Along the wall, 0.6 m in front of it: inside the curtain's world AABB, outside the curtain.
        $player = $this->character(-1.8, -0.6);
        $step = $this->frame->direction(new Vec3(2.0 * self::DT, 0.0, 0.0));
        for ($i = 0; $i < 108; $i++) {
            $player->position = $player->position->add($step);
            $this->world->update(self::DT);
        }
        self::assertEqualsWithDelta(1.8, $this->local($player)->x, 0.01);
        self::assertEqualsWithDelta(-0.6, $this->local($player)->z, 0.01);
    }

    // ─── Triggers ────────────────────────────────────────────────────────

    /** @param \Closure(RollerShutter): void $configure */
    private function configured(\Closure $configure, float $yaw = 0.0, ?RollerShutterSystem $system = null): void
    {
        $this->gate($yaw, DoorBuilder::rollerShutter(self::WIDTH, self::HEIGHT, openSpeed: 1.5, approachRadius: 2.0)
            ->configure($configure), $system);
    }

    public function testWithNoTriggerItStaysShut(): void
    {
        $this->configured(static function (RollerShutter $s): void {
            $s->proximity = false;
            $s->command = false;
        });
        $player = $this->character(0.0, 0.34);
        $this->shutter->hold();
        $this->world->getComponent($this->gateId, Signals::class)->set('open', true);
        self::assertFalse($this->shutter->press());
        $this->run_(3.0);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
        self::assertEqualsWithDelta(0.34, $this->local($player)->z, 1e-9);
    }

    #[DataProvider('yaws')]
    public function testItMayOpenFromOneSideOnly(float $yaw): void
    {
        foreach ([[RollerShutterSides::Front, 1.0], [RollerShutterSides::Back, -1.0]] as [$sides, $sign]) {
            $this->configured(static function (RollerShutter $s) use ($sides): void {
                $s->sides = $sides;
            }, $yaw);
            $player = $this->character(0.0, -$sign * 1.5);
            $this->run_(0.5);
            self::assertSame(0.0, $this->shutter->lift, $sides->value);
            $this->moveTo($player, 0.0, $sign * 1.5);
            $this->run_(0.5);
            self::assertGreaterThan(0.0, $this->shutter->lift, $sides->value);
        }
    }

    public function testTheGameNarrowsWhoOpensIt(): void
    {
        $wanted = null;
        $this->gate(system: new RollerShutterSystem(opensFor: static function (int $body) use (&$wanted): bool {
            return $body === $wanted;
        }));
        $this->character(0.0, 1.0);
        $this->run_(0.5);
        self::assertSame(0.0, $this->shutter->lift);
        $this->character(1.0, 1.0);
        foreach ($this->world->query(CharacterController3D::class) as $entity) {
            $wanted = $entity->id;
        }
        $this->run_(0.5);
        self::assertGreaterThan(0.0, $this->shutter->lift);
    }

    public function testAButtonOpensItAndItClosesByItself(): void
    {
        $this->configured(static function (RollerShutter $s): void {
            $s->proximity = false;
            $s->manual = true;
            $s->closeDelay = 1.0;
        });
        self::assertTrue($this->shutter->press());
        $this->run_(2.1);
        self::assertSame(RollerShutterState::Open, $this->shutter->state);
        $this->run_(0.8);
        self::assertSame(RollerShutterState::Open, $this->shutter->state);
        $this->run_(2.5);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
    }

    public function testPressingAgainClosesItAtOnce(): void
    {
        $this->configured(static function (RollerShutter $s): void {
            $s->manual = true;
        });
        $this->shutter->press();
        $this->run_(1.0);
        $this->shutter->press();
        $this->run_(0.1);
        self::assertSame(RollerShutterState::Closing, $this->shutter->state);
        $this->shutter->press();
        $this->run_(2.5);
        self::assertSame(RollerShutterState::Open, $this->shutter->state);
    }

    public function testWithoutAutoCloseItStaysOpen(): void
    {
        $this->configured(static function (RollerShutter $s): void {
            $s->autoClose = false;
            $s->manual = true;
        });
        $player = $this->character(0.0, 1.5);
        $this->run_(2.5);
        $this->moveTo($player, 0.0, 9.0);
        $this->run_(20.0);
        self::assertSame(RollerShutterState::Open, $this->shutter->state);

        $this->shutter->close();
        $this->run_(2.5);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);

        $this->shutter->press();
        $this->run_(20.0);
        self::assertSame(RollerShutterState::Open, $this->shutter->state);
        $this->shutter->press();
        $this->run_(2.5);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
    }

    public function testALockedGateIgnoresEveryTrigger(): void
    {
        $this->configured(static function (RollerShutter $s): void {
            $s->manual = true;
            $s->locked = true;
        });
        $player = $this->character(0.0, 0.34);
        $this->shutter->hold();
        self::assertFalse($this->shutter->press());
        $this->run_(3.0);
        self::assertSame(0.0, $this->shutter->lift);
        self::assertEqualsWithDelta(0.34, $this->local($player)->z, 1e-9);

        $this->shutter->unlock();
        $this->run_(2.5);
        self::assertSame(RollerShutterState::Open, $this->shutter->state);

        $this->moveTo($player, 0.0, 1.5);
        $this->shutter->lock();
        $this->run_(2.5);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state, 'locking shuts it, player waiting or not');
    }

    public function testAnOpeningDelayIsWaitedOutOnce(): void
    {
        $this->configured(static function (RollerShutter $s): void {
            $s->openDelay = 1.0;
        });
        $this->shutter->hold();
        $this->run_(0.9);
        self::assertSame(0.0, $this->shutter->lift);
        $this->shutter->release();
        $this->run_(0.1);
        $this->shutter->hold();
        $this->run_(0.9);
        self::assertSame(0.0, $this->shutter->lift, 'a trigger that went away starts over');
        $this->run_(1.1);
        self::assertEqualsWithDelta(1.5, $this->shutter->lift, 0.05);
    }

    // ─── Stop ────────────────────────────────────────────────────────────

    #[DataProvider('yaws')]
    public function testAStoppingGateWaitsForTheGatewayToClear(float $yaw): void
    {
        $this->configured(static function (RollerShutter $s): void {
            $s->obstruction = RollerShutterObstruction::Stop;
        }, $yaw);
        $this->halfClosed();
        $lift = $this->shutter->lift;
        $crate = $this->carrier(1.0, 0.0, new GateActivator(height: 0.5, opens: false));
        $this->run_(5.0);
        self::assertSame(RollerShutterState::Blocked, $this->shutter->state);
        self::assertSame($lift, $this->shutter->lift);
        $this->moveTo($crate, 1.0, 3.0);
        $this->run_(3.0);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
    }

    public function testTheGameSaysWhatIsInTheWay(): void
    {
        $this->configured(static function (RollerShutter $s): void {
            $s->blockForGroups = ['freight'];
            $s->blockForCharacters = false;
        });
        $this->halfClosed();
        $this->carrier(-1.0, 0.0, new GateActivator(group: 'debris', opens: false));
        $this->carrier(0.0, 0.0, new GateActivator(group: 'freight', opens: false, blocks: false));
        $this->run_(3.0);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
    }

    public function testTheGameNarrowsWhatIsInTheWay(): void
    {
        $this->gate(system: new RollerShutterSystem(blocksFor: static fn (): bool => false));
        $this->halfClosed();
        $this->carrier(0.0, 0.0, new GateActivator(opens: false));
        $this->run_(3.0);
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
    }

    // ─── Crush ───────────────────────────────────────────────────────────

    /** @var list<RollerShutterCrushed> */
    private array $events = [];

    private function crusher(float $yaw = 0.0, float $damage = 2.0): void
    {
        $this->events = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->listen(RollerShutterCrushed::class, function (RollerShutterCrushed $event): void {
            $this->events[] = $event;
        });
        $this->configured(static function (RollerShutter $s) use ($damage): void {
            $s->obstruction = RollerShutterObstruction::Crush;
            $s->openForCharacters = false;
            $s->restOpen = true;
            $s->crushDamage = $damage;
        }, $yaw, new RollerShutterSystem($dispatcher));
        $this->run_(0.1);
    }

    private function victim(float $z = 0.0): Transform3D
    {
        $transform = $this->character(0.5, $z);
        foreach ($this->world->query(CharacterController3D::class) as $entity) {
            $entity->attach(new Health(maxHp: 5, team: Team::Player));
        }

        return $transform;
    }

    private function hp(): int
    {
        foreach ($this->world->query(Health::class) as $entity) {
            return $entity->get(Health::class)->hp;
        }
        self::fail('no Health');
    }

    #[DataProvider('yaws')]
    public function testACrushingGateCatchesOnceAndNeitherThrowsNorBuriesTheBody(float $yaw): void
    {
        $this->crusher($yaw);
        $player = $this->victim();
        $this->shutter->restOpen = false;
        $this->run_(5.0);

        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
        self::assertCount(1, $this->events);
        self::assertSame(2.0, $this->events[0]->damage);
        self::assertSame($this->gateId, $this->events[0]->gateId);
        self::assertSame(3, $this->hp());
        self::assertSame([$this->events[0]->bodyId], $this->shutter->caughtBodies());
        self::assertEqualsWithDelta(0.5, $this->local($player)->x, 1e-6);
        self::assertEqualsWithDelta(0.0, $this->local($player)->z, 1e-6);
        self::assertEqualsWithDelta(self::TALL / 2.0, $player->position->y, 0.01);
        self::assertFalse($this->blockedAt(1.0, 0.5), 'no collider inside the body');
        self::assertTrue($this->blockedAt(2.5, 0.5), 'the rest of the curtain is solid');
        self::assertEqualsWithDelta(0.0, $this->curtain->position->y, 1e-9, 'the drawn curtain is down');

        // Out to one side, then the curtain is solid again.
        $this->walk($player, 2.0, 1.0);
        self::assertEqualsWithDelta(2.0, $this->local($player)->z, 0.01);
        self::assertTrue($this->blockedAt(0.1, 0.5));
        $this->walk($player, -2.0, 1.5);
        self::assertGreaterThan(0.3, $this->local($player)->z, 'blocked from outside');
        self::assertCount(1, $this->events);
    }

    public function testEveryClosingReportsAgainAndOnlyHealthIsDamaged(): void
    {
        $this->crusher();
        $this->carrier(-1.0, 0.0, new GateActivator(height: 0.5, opens: false));
        foreach ([1, 2] as $closing) {
            $this->shutter->restOpen = false;
            $this->run_(5.0);
            self::assertCount($closing, $this->events);
            self::assertSame(0.0, $this->events[$closing - 1]->damage);
            $this->shutter->restOpen = true;
            $this->run_(3.0);
            self::assertSame([], $this->shutter->caughtBodies());
        }
    }

    public function testBodiesOutsideTheCurtainPlaneAreNotCaught(): void
    {
        $this->crusher();
        $this->victim(0.6);     // in the clearance, not under the curtain
        $this->shutter->restOpen = false;
        $this->run_(5.0);
        self::assertSame([], $this->events);
        self::assertSame(5, $this->hp());
        self::assertSame(RollerShutterState::Closed, $this->shutter->state);
    }

    public function testAPlayerDeathGoesThroughTheShooterState(): void
    {
        $this->crusher(damage: 50.0);
        $state = new ShooterGameState();
        $this->world->createEntity()->attach($state);
        $lives = $state->lives;
        $this->victim();
        $this->shutter->restOpen = false;
        $this->run_(5.0);
        self::assertSame($lives - 1, $state->lives);
    }

    // ─── Writes ──────────────────────────────────────────────────────────

    public function testAGateAtRestWritesNothing(): void
    {
        $this->gate();
        $this->run_(0.2);
        $matrix = $this->curtain->worldMatrix;
        $size = $this->world->getComponent($this->gateId, BoxCollider3D::class)->size;
        $this->run_(0.2);
        self::assertSame($matrix, $this->curtain->worldMatrix);
        self::assertSame($size, $this->world->getComponent($this->gateId, BoxCollider3D::class)->size);
    }

    public function testTheCurtainIsNeverScaled(): void
    {
        $this->gate();
        $renderer = $this->world->getComponent($this->gateId, MeshRenderer::class);
        $this->shutter->hold();
        $this->run_(1.0);
        self::assertSame(1.0, $this->curtain->scale->y);
        self::assertStringEndsWith('_8', $renderer->meshId, '1.5 m closed = 8 slats of 0.2 m');
        self::assertEqualsWithDelta(1.5, $this->curtain->position->y, 1e-9);
    }
}
