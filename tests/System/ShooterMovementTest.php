<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\ShooterController;
use PHPolygon\Component\ShooterIntent;
use PHPolygon\Component\ShooterMovement;
use PHPolygon\Component\ShooterStamina;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\Component\WeaponMagazine;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\Physics3DSystem;
use PHPolygon\System\ShooterControllerSystem;
use PHPUnit\Framework\TestCase;

/** Sprint, jump and stamina of a first-person shooter body driven by intent data. */
class ShooterMovementTest extends TestCase
{
    private const DT = 1.0 / 60.0;
    private const SPEED = 0.1;

    private World $world;
    private Entity $player;
    private ShooterIntent $intent;

    protected function setUp(): void
    {
        $this->spawn(new ShooterStamina(capacity: 10.0, drainPerTick: 1.0, regenPerTick: 2.0, regenDelayTicks: 3, jumpCost: 4.0, recovery: 5.0));
    }

    public function testSprintingWalksForwardFasterAndDrainsStamina(): void
    {
        $this->intent->moveForward = 1.0;
        $this->intent->sprint = true;

        $this->assertEqualsWithDelta(self::SPEED * 1.5, $this->tickAndMeasure(), 1e-9);
        $this->assertTrue($this->controller()->sprinting);
        $this->assertEqualsWithDelta(9.0, $this->stamina()->value, 1e-9);
    }

    public function testOnlyForwardCanBeSprinted(): void
    {
        $this->intent->sprint = true;
        foreach ([[0.0, -1.0], [1.0, 0.0], [0.0, 0.0]] as [$right, $forward]) {
            $this->intent->moveRight = $right;
            $this->intent->moveForward = $forward;
            $this->assertLessThanOrEqual(self::SPEED + 1e-9, $this->tickAndMeasure());
            $this->assertFalse($this->controller()->sprinting);
        }
        $this->assertEqualsWithDelta(10.0, $this->stamina()->value, 1e-9);
    }

    public function testTriggerReloadAndClearingEndASprint(): void
    {
        $this->intent->moveForward = 1.0;
        $this->intent->sprint = true;
        foreach (['fire', 'reload', 'clearMalfunction'] as $busy) {
            $this->intent->{$busy} = true;
            $this->assertEqualsWithDelta(self::SPEED, $this->tickAndMeasure(), 1e-9, $busy);
            $this->assertFalse($this->controller()->sprinting, $busy);
            $this->intent->{$busy} = false;
        }
        $this->assertEqualsWithDelta(self::SPEED * 1.5, $this->tickAndMeasure(), 1e-9);
    }

    public function testARunningReloadBlocksTheSprint(): void
    {
        $magazine = new WeaponMagazine(capacity: 10);
        $magazine->reloading = 5;
        $this->player->attach($magazine);
        $this->intent->moveForward = 1.0;
        $this->intent->sprint = true;

        $this->assertEqualsWithDelta(self::SPEED, $this->tickAndMeasure(), 1e-9);
    }

    public function testAnEmptyPoolEndsTheSprintUntilItHasRecovered(): void
    {
        $this->intent->moveForward = 1.0;
        $this->intent->sprint = true;
        for ($i = 0; $i < 10; $i++) {
            $this->assertEqualsWithDelta(self::SPEED * 1.5, $this->tickAndMeasure(), 1e-9, "tick $i");
        }
        $this->assertTrue($this->stamina()->exhausted);
        $this->assertEqualsWithDelta(self::SPEED, $this->tickAndMeasure(), 1e-9);

        // 3 ticks of delay (one of them just passed), then 2 per tick up to the recovery mark of 5.
        $walked = 0;
        while ($this->stamina()->exhausted) {
            $this->tickAndMeasure();
            $this->assertLessThan(20, ++$walked);
        }
        $this->assertSame(5, $walked);
        $this->assertEqualsWithDelta(self::SPEED * 1.5, $this->tickAndMeasure(), 1e-9);
    }

    public function testStaminaComesBackAfterADelayAndStopsAtTheCapacity(): void
    {
        $this->intent->moveForward = 1.0;
        $this->intent->sprint = true;
        $this->tickAndMeasure();
        $this->tickAndMeasure();
        $this->intent->sprint = false;
        for ($i = 0; $i < 3; $i++) {
            $this->tickAndMeasure();
            $this->assertEqualsWithDelta(8.0, $this->stamina()->value, 1e-9);
        }
        $this->tickAndMeasure();
        $this->assertEqualsWithDelta(10.0, $this->stamina()->value, 1e-9);
        $this->tickAndMeasure();
        $this->assertEqualsWithDelta(10.0, $this->stamina()->value, 1e-9);
    }

    public function testWithoutAStaminaComponentSprintingNeverTires(): void
    {
        $this->spawn(null);
        $this->intent->moveForward = 1.0;
        $this->intent->sprint = true;
        for ($i = 0; $i < 600; $i++) {
            $this->tickAndMeasure();
        }
        $this->assertTrue($this->controller()->sprinting);
    }

    public function testAJumpLeavesTheGroundOncePerPressAndLandsAgain(): void
    {
        $this->land();
        $floor = $this->height();
        $this->intent->jump = true;

        $this->world->update(self::DT);
        $this->assertSame(1, $this->controller()->jumps);
        $this->assertFalse($this->body()->isGrounded);
        $this->assertEqualsWithDelta(6.0, $this->stamina()->value, 1e-9);

        $apex = $this->height();
        for ($i = 0; $i < 120; $i++) {
            $this->world->update(self::DT);
            $apex = max($apex, $this->height());
        }
        // v^2 / 2g with v = 3.2.
        $this->assertEqualsWithDelta(0.52, $apex - $floor, 0.05);
        $this->assertTrue($this->body()->isGrounded);
        $this->assertEqualsWithDelta($floor, $this->height(), 1e-6);
        $this->assertSame(1, $this->controller()->jumps, 'a held key jumps once');

        $this->intent->jump = false;
        $this->world->update(self::DT);
        $this->intent->jump = true;
        $this->world->update(self::DT);
        $this->assertSame(2, $this->controller()->jumps);
    }

    public function testThereIsNoSecondJumpInTheAirAndNoneWithoutStamina(): void
    {
        $this->land();
        $this->intent->jump = true;
        $this->world->update(self::DT);
        $this->intent->jump = false;
        $this->world->update(self::DT);
        $this->intent->jump = true;
        $this->world->update(self::DT);
        $this->assertSame(1, $this->controller()->jumps);

        $this->intent->jump = false;
        for ($i = 0; $i < 120; $i++) {
            $this->world->update(self::DT);
        }
        $this->stamina()->value = 3.0;
        $this->intent->jump = true;
        $this->world->update(self::DT);
        $this->assertSame(1, $this->controller()->jumps);
        $this->assertTrue($this->body()->isGrounded);
    }

    public function testASprintDoesNotStartInTheAirButCarriesThroughAJump(): void
    {
        // 10 points would run dry over the two seconds of the first jump.
        $this->spawn(null);
        $this->land();
        $this->intent->moveForward = 1.0;
        $this->intent->jump = true;
        $this->world->update(self::DT);
        $this->intent->sprint = true;
        $this->world->update(self::DT);
        $this->assertFalse($this->controller()->sprinting);

        $this->intent->jump = false;
        for ($i = 0; $i < 120; $i++) {
            $this->world->update(self::DT);
        }
        $this->assertTrue($this->controller()->sprinting);
        $this->intent->jump = true;
        $this->world->update(self::DT);
        $this->world->update(self::DT);
        $this->assertFalse($this->body()->isGrounded);
        $this->assertTrue($this->controller()->sprinting);
    }

    public function testAControllerWithoutJumpSpeedAndSprintFactorIgnoresBoth(): void
    {
        $this->spawn(null, sprint: 1.0, jump: 0.0);
        $this->land();
        $this->intent->moveForward = 1.0;
        $this->intent->sprint = true;
        $this->intent->jump = true;

        $this->assertEqualsWithDelta(self::SPEED, $this->tickAndMeasure(), 1e-9);
        $this->assertFalse($this->controller()->sprinting);
        $this->assertSame(0, $this->controller()->jumps);
        $this->assertTrue($this->body()->isGrounded);
    }

    private function spawn(?ShooterStamina $stamina, float $sprint = 1.5, float $jump = 3.2): void
    {
        $this->world = new World();
        $this->world->createEntity()
            ->attach(new Transform3D(new Vec3(0.0, -0.5, 0.0)))
            ->attach(new BoxCollider3D(new Vec3(1000.0, 1.0, 1000.0), isStatic: true));
        $this->intent = new ShooterIntent();
        $this->player = $this->world->createEntity()
            ->attach(new Transform3D(new Vec3(0.0, 0.9, 0.0)))
            ->attach(new ShooterController(ShooterMovement::FirstPerson, moveSpeed: self::SPEED, sprintFactor: $sprint, jumpSpeed: $jump))
            ->attach(new CharacterController3D())
            ->attach(new Weapon())
            ->attach($this->intent);
        if ($stamina !== null) {
            $this->player->attach($stamina);
        }
        $this->world->addSystem(new ShooterControllerSystem());
        $this->world->addSystem(new Physics3DSystem());
        $this->land();
    }

    private function land(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->world->update(self::DT);
        }
    }

    /** @return float metres walked on the ground plane in one tick */
    private function tickAndMeasure(): float
    {
        $from = $this->player->get(Transform3D::class)->position;
        $this->world->update(self::DT);
        $to = $this->player->get(Transform3D::class)->position;

        return hypot($to->x - $from->x, $to->z - $from->z);
    }

    private function height(): float
    {
        return $this->player->get(Transform3D::class)->position->y;
    }

    private function controller(): ShooterController
    {
        return $this->player->get(ShooterController::class);
    }

    private function body(): CharacterController3D
    {
        return $this->player->get(CharacterController3D::class);
    }

    private function stamina(): ShooterStamina
    {
        return $this->player->get(ShooterStamina::class);
    }
}
