<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\HaulLink;
use PHPolygon\Component\HumanoidHaul;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\RouteFollower;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\HaulLinkSystem;
use PHPolygon\System\RouteFollowerSystem;
use PHPolygon\Transport\RouteEnd;
use PHPUnit\Framework\TestCase;

/** A figure on a cart: at its place, facing along, walking at the cart's speed, hands on its handles. */
final class HaulLinkSystemTest extends TestCase
{
    private const float DT = 1.0 / 60.0;

    private World $world;

    protected function setUp(): void
    {
        $this->world = new World();
        $this->world->addSystem(new RouteFollowerSystem());
        $this->world->addSystem(new HaulLinkSystem());
    }

    /** @param list<Vec3> $points */
    private function cart(array $points, bool $slope = false): int
    {
        $cart = $this->world->createEntity();
        $follower = new RouteFollower($points, 2.0, RouteEnd::Once, width: 1.0, length: 2.0);
        $follower->followSlope = $slope;
        $cart->attach(new Transform3D());
        $cart->attach($follower);

        return $cart->id;
    }

    private function figure(HaulLink $link, bool $body = false): int
    {
        $figure = $this->world->createEntity();
        $figure->attach(new Transform3D());
        $figure->attach(new NavMeshAgent());
        $figure->attach($link);
        if ($body) {
            $figure->attach(new CharacterController3D(height: 1.8, radius: 0.4));
        }

        return $figure->id;
    }

    private function elapse(float $seconds): void
    {
        for ($i = (int) round($seconds / self::DT); $i > 0; $i--) {
            $this->world->update(self::DT);
        }
    }

    private static function near(Vec3 $expected, Vec3 $actual, float $delta = 1e-6): void
    {
        self::assertEqualsWithDelta($expected->x, $actual->x, $delta, 'x');
        self::assertEqualsWithDelta($expected->y, $actual->y, $delta, 'y');
        self::assertEqualsWithDelta($expected->z, $actual->z, $delta, 'z');
    }

    public function testThePusherStandsBehindTheHandlesAndFacesTheWayTheCartGoes(): void
    {
        $cart = $this->cart([new Vec3(0.0, 0.0, 0.0), new Vec3(10.0, 0.0, 0.0), new Vec3(10.0, 0.0, 10.0)]);
        $figure = $this->figure(HaulLink::push($cart, 0.5, 0.95, -1.0, 0.4));

        $this->elapse(1.0);
        // Cart at x = 2 facing +X: handles 1 m behind its middle, the figure 0.4 m further back.
        self::near(new Vec3(2.0 - 1.4, 0.0, 0.0), $this->world->getComponent($figure, Transform3D::class)->position, 1e-3);
        $forward = $this->world->getComponent($figure, Transform3D::class)->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
        self::assertEqualsWithDelta(1.0, $forward->x, 1e-6);

        $this->elapse(6.0);
        // Round the corner: the cart at (10, 0, 4) faces +Z, the figure 1.4 m behind its middle, facing +Z too.
        $root = $this->world->getComponent($figure, Transform3D::class);
        self::near(new Vec3(10.0, 0.0, 4.0 - 1.4), $root->position, 0.05);
        self::assertEqualsWithDelta(1.0, $root->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0))->z, 1e-6);
    }

    public function testTheHandsAreOnTheHandlesInWorldSpaceAndFollowTheCartsPitch(): void
    {
        $cart = $this->cart([new Vec3(0.0, 0.0, 0.0), new Vec3(10.0, 0.0, 0.0), new Vec3(20.0, 2.0, 0.0), new Vec3(30.0, 2.0, 0.0)], slope: true);
        $figure = $this->figure(HaulLink::push($cart, 0.5, 0.95, -1.0, 0.4));

        $this->elapse(7.6);
        $cartTransform = $this->world->getComponent($cart, Transform3D::class);
        $haul = $this->world->getComponent($figure, HumanoidHaul::class);
        self::assertTrue($haul->worldSpace);
        self::assertFalse($haul->groundRelative);

        $matrix = $cartTransform->getLocalMatrix();
        self::near($matrix->transformPoint(new Vec3(-0.25, 0.95, -1.0)), $haul->rightGrip);
        self::near($matrix->transformPoint(new Vec3(0.25, 0.95, -1.0)), $haul->leftGrip);
        // On the ramp the handles tilt with the cart: the rear ones lie lower than the middle's height.
        $angle = atan(0.2);
        self::assertEqualsWithDelta(0.95 * cos($angle) - sin($angle), $haul->rightGrip->y - $cartTransform->position->y, 1e-3);
    }

    public function testThePullerWalksAheadAndTheFigureMovesAtTheCartsSpeed(): void
    {
        $cart = $this->cart([new Vec3(0.0, 0.0, 0.0), new Vec3(20.0, 0.0, 0.0)]);
        $figure = $this->figure(HaulLink::pull($cart, 0.44, 0.85, 1.0, 0.3));

        $this->elapse(0.5);
        $root = $this->world->getComponent($figure, Transform3D::class);
        // Cart at x = 1: handles 1 m ahead of its middle, the figure 0.3 m beyond them.
        self::near(new Vec3(1.0 + 1.3, 0.0, 0.0), $root->position, 1e-3);
        $velocity = $this->world->getComponent($figure, NavMeshAgent::class)->currentVelocity;
        self::assertEqualsWithDelta(2.0, $velocity->x, 1e-3);
        self::assertEqualsWithDelta(0.0, $velocity->z, 1e-6);
    }

    public function testTheCartDoesNotWaitForItsOwnCrewButStillForOthers(): void
    {
        $cart = $this->cart([new Vec3(0.0, 0.0, 0.0), new Vec3(20.0, 0.0, 0.0)]);
        $follower = $this->world->getComponent($cart, RouteFollower::class);
        $puller = $this->figure(HaulLink::pull($cart, 0.44, 0.85, 1.0, 0.3), body: true);
        $this->elapse(12.0);

        self::assertTrue($follower->isCrew($puller));
        self::assertFalse($follower->isBlocked());
        self::assertEqualsWithDelta(20.0, $this->world->getComponent($cart, Transform3D::class)->position->x, 1e-6);

        // A bystander in the way is still waited for.
        $follower->restart();
        $bystander = $this->world->createEntity();
        $bystander->attach(new Transform3D(new Vec3(10.0, 0.9, 0.0)));
        $bystander->attach(new CharacterController3D(height: 1.8, radius: 0.4));
        $this->elapse(12.0);
        self::assertTrue($follower->isBlocked());
        self::assertSame($bystander->id, $follower->blockedBy);
    }

    public function testTwoFiguresCarryOneCarrierAtItsEnds(): void
    {
        $cart = $this->cart([new Vec3(0.0, 0.0, 0.0), new Vec3(20.0, 0.0, 0.0)]);
        $front = $this->figure(HaulLink::carryEnd($cart, new Vec3(-0.3, 0.8, 1.0), new Vec3(0.3, 0.8, 1.0), new Vec3(0.0, 0.0, 1.5)));
        $back = $this->figure(HaulLink::carryEnd($cart, new Vec3(-0.3, 0.8, -1.0), new Vec3(0.3, 0.8, -1.0), new Vec3(0.0, 0.0, -1.5)));

        $this->elapse(1.0);
        self::assertEqualsWithDelta(2.0 + 1.5, $this->world->getComponent($front, Transform3D::class)->position->x, 1e-3);
        self::assertEqualsWithDelta(2.0 - 1.5, $this->world->getComponent($back, Transform3D::class)->position->x, 1e-3);
        self::assertEqualsWithDelta(3.0, $this->world->getComponent($front, HumanoidHaul::class)->rightGrip->x, 1e-3);
        self::assertEqualsWithDelta(1.0, $this->world->getComponent($back, HumanoidHaul::class)->leftGrip->x, 1e-3);
    }

    public function testAFigureWhoseCarrierIsGoneStaysWhereItIs(): void
    {
        $cart = $this->cart([new Vec3(0.0, 0.0, 0.0), new Vec3(20.0, 0.0, 0.0)]);
        $figure = $this->figure(HaulLink::pull($cart, 0.44, 0.85, 1.0, 0.3));
        $this->elapse(0.5);
        $at = $this->world->getComponent($figure, Transform3D::class)->position;

        $this->world->destroyEntity($cart);
        $this->elapse(0.5);

        self::near($at, $this->world->getComponent($figure, Transform3D::class)->position);
    }

    public function testTheLinkSurvivesTheSerializer(): void
    {
        $link = HaulLink::push(7, 0.5, 0.95, -1.0, 0.4, 0.25);
        $data = (new \PHPolygon\ECS\Serializer\AttributeSerializer())->toArray($link);
        $back = (new \PHPolygon\ECS\Serializer\AttributeSerializer())->fromArray($data, HaulLink::class);

        self::assertInstanceOf(HaulLink::class, $back);
        self::assertSame(7, $back->carrierId);
        self::assertEqualsWithDelta(0.25, $back->lean, 1e-9);
        self::near($link->stand, $back->stand);
        self::near($link->leftHandle, $back->leftHandle);
    }
}
