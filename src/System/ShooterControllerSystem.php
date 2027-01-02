<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Camera3DComponent;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\ShooterController;
use PHPolygon\Component\ShooterGameState;
use PHPolygon\Component\ShooterIntent;
use PHPolygon\Component\ShooterMovement;
use PHPolygon\Component\ShooterStamina;
use PHPolygon\Component\ShooterStatus;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\Component\WeaponMagazine;
use PHPolygon\Component\WeaponReliability;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Runtime\InputInterface;
use PHPolygon\Runtime\Window;

/**
 * Drives the player {@see ShooterController}: planar strafing within bounds
 * (arcade / rail) or mouse-look + WASD (first-person), and sets the owner
 * {@see Weapon}'s {@see Weapon::$firing} intent and {@see Weapon::$aim} each
 * tick. Movement is in per-tick units. Freezes while the
 * {@see ShooterGameState} is not {@see ShooterStatus::Playing}.
 *
 * A first-person entity with a {@see ShooterIntent} is driven by that data
 * instead of the input devices.
 */
class ShooterControllerSystem extends AbstractSystem
{
    private const KEY_LEFT    = [65, 263]; // A, Left
    private const KEY_RIGHT   = [68, 262]; // D, Right
    private const KEY_FORWARD = [87, 265]; // W, Up
    private const KEY_BACK    = [83, 264]; // S, Down
    private const KEY_FIRE    = [32];      // Space
    private const MOUSE_LEFT  = 0;         // GLFW_MOUSE_BUTTON_LEFT

    private bool $captured = false;
    private bool $firstMouse = true;
    private float $lastMouseX = 0.0;
    private float $lastMouseY = 0.0;

    public function __construct(
        private readonly ?InputInterface $input = null,
        private readonly ?Window $window = null,
    ) {}

    public function update(World $world, float $dt): void
    {
        $state = $this->findState($world);
        $frozen = $state !== null && $state->status !== ShooterStatus::Playing;

        foreach ($world->query(ShooterController::class, Transform3D::class) as $entity) {
            $sc = $entity->get(ShooterController::class);
            $tf = $entity->get(Transform3D::class);
            $weapon = $entity->tryGet(Weapon::class);

            if ($frozen) {
                $sc->sprinting = false;
                if ($weapon !== null) {
                    $weapon->firing = false;
                }
                continue;
            }

            $intent = $sc->mode === ShooterMovement::FirstPerson ? $entity->tryGet(ShooterIntent::class) : null;
            if ($intent === null && $this->input === null) {
                continue;
            }

            if ($intent !== null) {
                $sc->yaw = $intent->yaw;
                $sc->pitch = $intent->pitch;
                $factor = $this->exert($entity, $sc, $intent);
                $aim = $this->walk($sc, $tf, $entity->tryGet(Camera3DComponent::class), $intent->moveRight, $intent->moveForward, $factor);
                $reliability = $entity->tryGet(WeaponReliability::class);
                if ($reliability !== null && $intent->clearMalfunction) {
                    $reliability->clearRequested = true;
                }
                $magazine = $entity->tryGet(WeaponMagazine::class);
                if ($magazine !== null && $intent->reload) {
                    $magazine->reloadRequested = true;
                }
            } else {
                $aim = $sc->mode === ShooterMovement::FirstPerson
                    ? $this->stepFirstPerson($sc, $tf, $entity->tryGet(Camera3DComponent::class))
                    : $this->stepPlanar($sc, $tf);
            }

            if ($weapon !== null) {
                $weapon->aim = $aim;
                $weapon->firing = $intent !== null ? $intent->fire : $this->firePressed();
            }
        }
    }

    /** Strafe on X/Y, clamped to the controller bounds; aim straight down -Z. */
    private function stepPlanar(ShooterController $sc, Transform3D $tf): Vec3
    {
        $ax = ($this->anyDown(self::KEY_RIGHT) ? 1.0 : 0.0) + ($this->anyDown(self::KEY_LEFT) ? -1.0 : 0.0);
        $ay = ($this->anyDown(self::KEY_FORWARD) ? 1.0 : 0.0) + ($this->anyDown(self::KEY_BACK) ? -1.0 : 0.0);

        $p = $tf->position;
        $x = $this->clamp($p->x + $ax * $sc->moveSpeed, $sc->boundsMin->x, $sc->boundsMax->x);
        $y = $this->clamp($p->y + $ay * $sc->moveSpeed, $sc->boundsMin->y, $sc->boundsMax->y);
        $tf->position = new Vec3($x, $y, $p->z);

        return new Vec3(0.0, 0.0, -1.0);
    }

    /** Mouse-look + WASD on the ground plane; aim follows the look direction. */
    private function stepFirstPerson(ShooterController $sc, Transform3D $tf, ?Camera3DComponent $cam): Vec3
    {
        if (!$this->captured && $this->window !== null) {
            $this->window->setCursorDisabled();
            $this->captured = true;
            $this->firstMouse = true;
        }

        $mx = $this->input?->getMouseX() ?? 0.0;
        $my = $this->input?->getMouseY() ?? 0.0;
        if ($this->firstMouse) {
            $this->lastMouseX = $mx;
            $this->lastMouseY = $my;
            $this->firstMouse = false;
        }
        $dx = $mx - $this->lastMouseX;
        $dy = $my - $this->lastMouseY;
        $this->lastMouseX = $mx;
        $this->lastMouseY = $my;

        $sc->yaw -= $dx * $sc->sensitivity;
        $sc->pitch -= $dy * $sc->sensitivity;

        $mz = ($this->anyDown(self::KEY_FORWARD) ? 1.0 : 0.0) + ($this->anyDown(self::KEY_BACK) ? -1.0 : 0.0);
        $mx2 = ($this->anyDown(self::KEY_RIGHT) ? 1.0 : 0.0) + ($this->anyDown(self::KEY_LEFT) ? -1.0 : 0.0);

        return $this->walk($sc, $tf, $cam, $mx2, $mz);
    }

    /**
     * Sprint, jump and stamina of one intent tick.
     *
     * @return float what the walking speed is multiplied with
     */
    private function exert(Entity $entity, ShooterController $sc, ShooterIntent $intent): float
    {
        $body = $entity->tryGet(CharacterController3D::class);
        $stamina = $entity->tryGet(ShooterStamina::class);
        $busy = $intent->fire || $intent->reload || $intent->clearMalfunction
            || $entity->tryGet(WeaponMagazine::class)?->isReloading() === true;
        $sc->sprinting = $sc->sprintFactor > 1.0 && $intent->sprint && $intent->moveForward > 0.0 && !$busy
            && ($stamina === null || !$stamina->exhausted)
            // A run starts on the ground; in the air it only carries on.
            && ($sc->sprinting || $body === null || $body->isGrounded);

        $jumped = false;
        if ($intent->jump && !$sc->jumpHeld && $sc->jumpSpeed > 0.0 && $body !== null && $body->isGrounded
            && ($stamina === null || $stamina->value >= $stamina->jumpCost)) {
            $body->velocity = new Vec3($body->velocity->x, $sc->jumpSpeed, $body->velocity->z);
            $body->isGrounded = false;
            $sc->jumps++;
            $jumped = true;
        }
        $sc->jumpHeld = $intent->jump;

        if ($stamina !== null) {
            $effort = ($sc->sprinting ? $stamina->drainPerTick : 0.0) + ($jumped ? $stamina->jumpCost : 0.0);
            if ($effort > 0.0) {
                $stamina->spend($effort);
            } else {
                $stamina->rest();
            }
        }

        return $sc->sprinting ? $sc->sprintFactor : 1.0;
    }

    /** Apply the controller's view angles and walk on the ground plane; returns the aim. */
    private function walk(ShooterController $sc, Transform3D $tf, ?Camera3DComponent $cam, float $right, float $ahead, float $factor = 1.0): Vec3
    {
        $limit = M_PI / 2 * 0.95;
        $sc->pitch = max(-$limit, min($limit, $sc->pitch));

        $rot = Quaternion::fromEuler($sc->pitch, $sc->yaw, 0.0);
        $tf->rotation = $rot;

        $forward = $rot->rotateVec3(new Vec3(0.0, 0.0, -1.0));
        $side = $rot->rotateVec3(new Vec3(1.0, 0.0, 0.0));

        // Flatten to the ground plane for movement.
        $fwd = $this->flatNorm($forward->x, $forward->z);
        $rgt = $this->flatNorm($side->x, $side->z);

        $vx = $fwd[0] * $ahead + $rgt[0] * $right;
        $vz = $fwd[1] * $ahead + $rgt[1] * $right;
        $len = sqrt($vx * $vx + $vz * $vz);
        if ($len > 1e-6) {
            // Never faster than moveSpeed; a half-pushed stick still walks slower.
            $scale = $sc->moveSpeed * $factor / max(1.0, $len);
            $vx *= $scale;
            $vz *= $scale;
            $p = $tf->position;
            $tf->position = new Vec3($p->x + $vx, $p->y, $p->z + $vz);
        }

        if ($cam !== null) {
            $cam->eyeOffset = new Vec3(0.0, $sc->eyeHeight, 0.0);
        }

        return $forward;
    }

    private function firePressed(): bool
    {
        if ($this->input?->isMouseButtonDown(self::MOUSE_LEFT) === true) {
            return true;
        }
        return $this->anyDown(self::KEY_FIRE);
    }

    /** @return array{0: float, 1: float} unit (x,z) on the ground plane */
    private function flatNorm(float $x, float $z): array
    {
        $len = sqrt($x * $x + $z * $z);
        return $len > 1e-6 ? [$x / $len, $z / $len] : [0.0, 0.0];
    }

    private function clamp(float $v, float $lo, float $hi): float
    {
        if ($lo > $hi) {
            return $v;
        }
        return max($lo, min($hi, $v));
    }

    /** @param list<int> $keys */
    private function anyDown(array $keys): bool
    {
        foreach ($keys as $k) {
            if ($this->input?->isKeyDown($k) === true) {
                return true;
            }
        }
        return false;
    }

    private function findState(World $world): ?ShooterGameState
    {
        foreach ($world->query(ShooterGameState::class) as $entity) {
            return $entity->get(ShooterGameState::class);
        }
        return null;
    }
}
