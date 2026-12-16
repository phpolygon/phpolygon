<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\BodyType;
use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\GateActivator;
use PHPolygon\Component\Health;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\RigidBody3D;
use PHPolygon\Component\RollerShutter;
use PHPolygon\Component\RollerShutterLeaf;
use PHPolygon\Component\RollerShutterObstruction;
use PHPolygon\Component\RollerShutterSides;
use PHPolygon\Component\RollerShutterState;
use PHPolygon\Component\ShooterGameState;
use PHPolygon\Component\Signals;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\RollerShutterCrushed;
use PHPolygon\Geometry\RollerShutterMesh;
use PHPolygon\Math\Vec3;
use PHPolygon\Motion\SignalSource;

/**
 * Moves every {@see RollerShutter}: decides whether it has to be open, moves the curtain,
 * and keeps its mesh and collider on the part that is still closed.
 *
 * Register after the systems and game code that move bodies and BEFORE
 * Physics3DSystem (like {@see DoorSystem}), so the gate judges this tick's positions and
 * physics collides with this tick's curtain. A gate at rest writes nothing.
 *
 * Bodies it sees: every {@see CharacterController3D}, every {@see GateActivator} and
 * every dynamic {@see RigidBody3D} with a box collider (the last never open a gate).
 * Dormant entities are not seen. `$opensFor` and `$blocksFor` let the game narrow what the
 * components already allow.
 *
 * **Crushing.** A {@see RollerShutterObstruction::Crush} curtain moves on through a body in
 * the way. When its bottom edge passes the body's top the body is caught: reported once per
 * closing ({@see RollerShutterCrushed}, {@see RollerShutter::caughtBodies()}) and, if it has
 * {@see Health}, damaged through {@see DamageSystem::damage()}. The collider never enters a
 * caught body: its bottom stays just above the highest one still under it (the drawn curtain
 * comes down all the way), so the body is neither thrown aside nor left inside geometry and
 * can walk out to either side; then the collider drops.
 */
class RollerShutterSystem extends AbstractSystem
{
    /** A curtain lower than this (m) is fully open: nothing to draw, nothing to collide with. */
    private const float GONE = 1e-4;

    /** Added to half the thickness: a body this close to the curtain plane touches it. */
    private const float TOUCH = 0.05;

    /** Room left around a caught body (m). */
    private const float SKIN = 0.01;

    /** A body has to reach this far (m) into the height of the opening to count. */
    private const float HEIGHT_SLACK = 0.05;

    /**
     * @param (\Closure(int, int, World): bool)|null $opensFor (body id, gate id, world); false = this body does not open this gate
     * @param (\Closure(int, int, World): bool)|null $blocksFor (body id, gate id, world); false = this body is not in this gate's way
     */
    public function __construct(
        private readonly ?EventDispatcher $events = null,
        private readonly ?\Closure $opensFor = null,
        private readonly ?\Closure $blocksFor = null,
    ) {
    }

    public function update(World $world, float $dt): void
    {
        $bodies = null;
        /** @var list<RollerShutterCrushed> $crushed dispatched when the world is consistent */
        $crushed = [];
        foreach ($world->query(RollerShutter::class, Transform3D::class) as $entity) {
            $shutter = $entity->get(RollerShutter::class);
            $transform = $entity->get(Transform3D::class);
            $bodies ??= $this->bodies($world);
            $local = $this->localBodies($world, $entity->id, $shutter, $transform, $bodies);
            array_push($crushed, ...$this->step($world, $entity->id, $shutter, $transform, $local, $dt));
        }
        foreach ($crushed as $event) {
            $this->events?->dispatch($event);
        }
    }

    /**
     * @param list<array{id: int, x: float, z: float, ex: float, ez: float, top: float, opens: bool, blocks: bool}> $bodies in the gate's frame
     * @return list<RollerShutterCrushed> the bodies caught in this step
     */
    private function step(
        World $world,
        int $gateId,
        RollerShutter $shutter,
        Transform3D $transform,
        array $bodies,
        float $dt,
    ): array {
        $halfWidth = $shutter->width * 0.5;
        $halfThickness = $shutter->thickness * 0.5;
        $keepFree = $halfThickness + max(0.0, $shutter->clearance);
        $radius = max($shutter->approachRadius, $halfThickness + self::TOUCH);
        $crush = $shutter->obstruction === RollerShutterObstruction::Crush;

        $occupied = false;      // in the gateway, clearance included
        $underCurtain = [];     // ids in the plane of the curtain itself
        $approached = false;
        foreach ($bodies as $body) {
            $across = abs($body['x']) - $body['ex'];
            $off = abs($body['z']) - $body['ez'];
            if ($body['blocks'] && $across < $halfWidth && $off < $keepFree) {
                $occupied = true;
                if ($off < $halfThickness) {
                    $underCurtain[$body['id']] = true;
                }
            }
            if ($body['opens']
                && $shutter->proximity
                && match ($shutter->sides) {
                    RollerShutterSides::Both => true,
                    RollerShutterSides::Front => $body['z'] >= 0.0,
                    RollerShutterSides::Back => $body['z'] <= 0.0,
                }
                && hypot(max(0.0, $across - $halfWidth), max(0.0, $off)) <= $radius
            ) {
                $approached = true;
            }
        }

        $first = $shutter->floorY === null;
        if ($first) {
            $shutter->floorY = $transform->position->y - $shutter->lift;
            if ($shutter->restOpen) {
                $shutter->lift = $shutter->height;
            } elseif ($underCurtain !== [] && $shutter->lift < $shutter->height) {
                // No curtain comes into being inside a body.
                if ($crush) {
                    $shutter->caught = $underCurtain;
                    $shutter->pinned = $underCurtain;
                } else {
                    $shutter->lift = $shutter->height;
                }
            }
            if ($shutter->leaf === RollerShutterLeaf::Slats) {
                RollerShutterMesh::registerHousing($shutter);
            }
        }

        if ($shutter->locked) {
            $shutter->latched = false;
        }
        $triggered = !$shutter->locked && (
            $approached
            || $shutter->latched
            || ($shutter->command && ($shutter->holds !== [] || $this->signalled($world, $gateId, $shutter)))
        );
        if (!$triggered) {
            $shutter->waited = 0.0;
        } elseif ($shutter->lift <= 0.0 && $shutter->waited < $shutter->openDelay - 1e-9) {
            $shutter->waited += $dt;
            $triggered = $shutter->waited >= $shutter->openDelay - 1e-9;
        }
        if ($triggered && !$shutter->autoClose) {
            $shutter->latched = true;
        }

        // A reversing curtain that is not fully down never comes down on anything.
        $reverse = $occupied && $shutter->lift > 0.0 && $shutter->obstruction === RollerShutterObstruction::Reverse;
        if ($triggered || $reverse) {
            $shutter->delayLeft = $shutter->closeDelay;
            $open = true;
        } else {
            $shutter->delayLeft = max(0.0, $shutter->delayLeft - $dt);
            $open = $shutter->restOpen || $shutter->delayLeft > 0.0;
        }
        $blocked = !$open && $occupied && $shutter->lift > 0.0 && $shutter->obstruction === RollerShutterObstruction::Stop;

        $before = $shutter->lift;
        $lift = match (true) {
            $open => min($shutter->height, $before + max(0.0, $shutter->openSpeed) * $dt),
            $blocked => $before,
            default => max(0.0, $before - max(0.0, $shutter->closeSpeed) * $dt),
        };
        $shutter->lift = $lift;
        $shutter->state = match (true) {
            $open && $lift >= $shutter->height => RollerShutterState::Open,
            $open => RollerShutterState::Opening,
            $blocked => RollerShutterState::Blocked,
            $lift <= 0.0 => RollerShutterState::Closed,
            default => RollerShutterState::Closing,
        };
        if ($lift > 0.0) {
            $shutter->waited = 0.0;     // the next wait starts from a closed gate
        }
        // An auto-closing gate is done with a press once it is open.
        if ($shutter->autoClose && $shutter->state === RollerShutterState::Open) {
            $shutter->latched = false;
        }

        $caught = [];
        $pinned = [];
        $bottom = $lift;
        if ($lift > $before) {
            $shutter->caught = [];
        } elseif ($crush) {
            $floor = (float) $shutter->floorY;
            foreach ($bodies as $body) {
                if (!$body['blocks']
                    || abs($body['x']) - $body['ex'] >= $halfWidth
                    || abs($body['z']) - $body['ez'] >= $halfThickness + self::SKIN
                ) {
                    continue;
                }
                $top = $body['top'] - $floor;
                // The edge passed the body's top in this tick (a fully open gate is above everything).
                $passed = $lift < $before && $top > $lift && ($before >= $shutter->height || $top <= $before + 1e-9);
                if ($passed && !isset($shutter->caught[$body['id']])) {
                    $shutter->caught[$body['id']] = true;
                    $caught[] = new RollerShutterCrushed($gateId, $body['id'], $this->hurt($world, $body['id'], $shutter));
                }
                // Only what the edge came down on: a body that left and pushes back in is blocked.
                if ($passed || isset($shutter->pinned[$body['id']])) {
                    $pinned[$body['id']] = true;
                    $bottom = max($bottom, min($shutter->height, $top + self::SKIN));
                }
            }
        }
        $shutter->pinned = $pinned;

        if ($first || $lift !== $before || $bottom !== $shutter->colliderBottom) {
            $shutter->colliderBottom = $bottom;
            $this->apply($world, $gateId, $shutter, $transform);
        }

        return $caught;
    }

    /** Damage a caught body through the engine's one damage entry point; returns what was applied. */
    private function hurt(World $world, int $bodyId, RollerShutter $shutter): float
    {
        $health = $world->tryGetComponent($bodyId, Health::class);
        if (!$health instanceof Health || $health->dead || $health->invuln > 0 || $shutter->crushDamage <= 0.0) {
            return 0.0;
        }
        $state = null;
        foreach ($world->query(ShooterGameState::class) as $entity) {
            $state = $entity->get(ShooterGameState::class);
            break;
        }
        DamageSystem::damage($world, $bodyId, $health, $shutter->crushDamage, $state);

        return $shutter->crushDamage;
    }

    /** Write the curtain's place, mesh and collider for its current lift. */
    private function apply(World $world, int $entityId, RollerShutter $shutter, Transform3D $transform): void
    {
        $closed = $shutter->height - $shutter->lift;
        $gone = $closed <= self::GONE;

        $collider = $world->tryGetComponent($entityId, BoxCollider3D::class);
        if ($collider instanceof BoxCollider3D) {
            $solid = $shutter->height - $shutter->colliderBottom;
            $passable = $solid <= self::GONE;
            $height = $passable ? 0.0 : $solid;
            // Offsets are from the curtain's origin, which is at the lift.
            $collider->size = new Vec3($shutter->width, $height, $shutter->thickness);
            $collider->offset = new Vec3(0.0, $shutter->colliderBottom - $shutter->lift + $height * 0.5, 0.0);
            $collider->isTrigger = $passable;
            // The physics cache is keyed on the world matrix alone; the size changed too.
            $collider->lastWorldMatrix = null;
            $collider->lastWorldMatrixArr = null;
        }

        $transform->position = new Vec3($transform->position->x, (float) $shutter->floorY + $shutter->lift, $transform->position->z);
        $transform->worldMatrix = $transform->getLocalMatrix();

        $renderer = $world->tryGetComponent($entityId, MeshRenderer::class);
        if ($renderer instanceof MeshRenderer && $shutter->leaf === RollerShutterLeaf::Portcullis) {
            // A rigid leaf: the same mesh at every height; it only slides. Hidden once fully open when the game asks for it.
            $mesh = RollerShutterMesh::registerLeaf($shutter);
            if ($renderer->meshId !== $mesh) {
                $renderer->meshId = $mesh;
            }
            $show = !($shutter->hideWhenOpen && $gone);
            if ($renderer->visible !== $show) {
                $renderer->visible = $show;
            }
        } elseif ($renderer instanceof MeshRenderer) {
            if (!$gone) {
                $mesh = RollerShutterMesh::registerCurtain($shutter, RollerShutterMesh::slatCount($closed, $shutter->slatHeight));
                if ($renderer->meshId !== $mesh) {
                    $renderer->meshId = $mesh;
                }
            }
            if ($renderer->visible === $gone) {
                $renderer->visible = !$gone;
            }
        }
    }

    private function signalled(World $world, int $entityId, RollerShutter $shutter): bool
    {
        if ($shutter->holdChannel === '') {
            return false;
        }
        $signals = $world->tryGetComponent(SignalSource::of($world, $entityId, $shutter->source), Signals::class);

        return $signals instanceof Signals && $signals->get($shutter->holdChannel);
    }

    /**
     * The bodies at the height of this gate, seen in its own frame (x along the opening,
     * z through it), with what each may do here.
     *
     * @param list<array{id: int, x: float, y: float, z: float, ax: array{float, float}, az: array{float, float}, hx: float, hy: float, hz: float, group: ?string, opens: bool, blocks: bool, rigid: bool}> $bodies
     * @return list<array{id: int, x: float, z: float, ex: float, ez: float, top: float, opens: bool, blocks: bool}>
     */
    private function localBodies(World $world, int $gateId, RollerShutter $shutter, Transform3D $transform, array $bodies): array
    {
        $right = $transform->rotation->rotateVec3(new Vec3(1.0, 0.0, 0.0));
        $through = $transform->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
        $origin = $transform->position;
        $ox = $origin->x;
        $oz = $origin->z;
        $floor = $shutter->floorY ?? $origin->y - $shutter->lift;

        // Nothing further from the gate's middle than this can matter, whichever way it is turned.
        $reach = $shutter->width * 0.5
            + max($shutter->approachRadius, $shutter->thickness * 0.5 + max(self::TOUCH, $shutter->clearance));

        $local = [];
        foreach ($bodies as $body) {
            $dx = $body['x'] - $ox;
            $dz = $body['z'] - $oz;
            $far = $reach + $body['hx'] + $body['hz'];
            if ($dx * $dx + $dz * $dz > $far * $far) {
                continue;
            }
            $top = $body['y'] + $body['hy'];
            if ($body['id'] === $gateId
                || $top <= $floor + self::HEIGHT_SLACK
                || $body['y'] - $body['hy'] >= $floor + $shutter->height - self::HEIGHT_SLACK
            ) {
                continue;
            }
            // Half extents of the body seen along the gate's axes (a circle has none to turn).
            if ($body['ax'] === [0.0, 0.0]) {
                $ex = $body['hx'];
                $ez = $body['hz'];
            } else {
                $ex = abs($body['ax'][0] * $right->x + $body['ax'][1] * $right->z) * $body['hx']
                    + abs($body['az'][0] * $right->x + $body['az'][1] * $right->z) * $body['hz'];
                $ez = abs($body['ax'][0] * $through->x + $body['ax'][1] * $through->z) * $body['hx']
                    + abs($body['az'][0] * $through->x + $body['az'][1] * $through->z) * $body['hz'];
            }

            if ($body['rigid']) {
                $opens = false;
                $blocks = $shutter->blockForRigidBodies;
            } else {
                $group = $body['group'];
                $opens = $body['opens'] && ($group === null
                    ? $shutter->openForCharacters
                    : $shutter->openForGroups === [] || in_array($group, $shutter->openForGroups, true));
                $blocks = $body['blocks'] && ($group === null
                    ? $shutter->blockForCharacters
                    : $shutter->blockForGroups === [] || in_array($group, $shutter->blockForGroups, true));
            }

            $local[] = [
                'id' => $body['id'],
                'x' => $dx * $right->x + $dz * $right->z,
                'z' => $dx * $through->x + $dz * $through->z,
                'ex' => $ex,
                'ez' => $ez,
                'top' => $top,
                'opens' => $opens && ($this->opensFor === null || ($this->opensFor)($body['id'], $gateId, $world)),
                'blocks' => $blocks && ($this->blocksFor === null || ($this->blocksFor)($body['id'], $gateId, $world)),
            ];
        }

        return $local;
    }

    /**
     * Every body a gate can notice: centre, half extents, the horizontal axes hx and hz run
     * along (zero for a character's circle) and the activator group (null = a plain character).
     *
     * @return list<array{id: int, x: float, y: float, z: float, ax: array{float, float}, az: array{float, float}, hx: float, hy: float, hz: float, group: ?string, opens: bool, blocks: bool, rigid: bool}>
     */
    private function bodies(World $world): array
    {
        $bodies = [];

        foreach ($world->query(CharacterController3D::class, Transform3D::class) as $entity) {
            if ($world->hasComponent($entity->id, GateActivator::class)) {
                continue;
            }
            $controller = $entity->get(CharacterController3D::class);
            $transform = $entity->get(Transform3D::class);
            $p = $transform->parentEntityId === null ? $transform->position : $transform->getWorldPosition();
            $bodies[] = [
                'id' => $entity->id, 'x' => $p->x, 'y' => $p->y, 'z' => $p->z,
                'ax' => [0.0, 0.0], 'az' => [0.0, 0.0],
                'hx' => $controller->radius, 'hy' => $controller->height * 0.5, 'hz' => $controller->radius,
                'group' => null, 'opens' => true, 'blocks' => true, 'rigid' => false,
            ];
        }

        foreach ($world->query(GateActivator::class, Transform3D::class) as $entity) {
            $activator = $entity->get(GateActivator::class);
            $transform = $entity->get(Transform3D::class);
            $p = $transform->parentEntityId === null ? $transform->position : $transform->getWorldPosition();
            $x = $transform->rotation->rotateVec3(new Vec3(1.0, 0.0, 0.0));
            $z = $transform->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
            $bodies[] = [
                'id' => $entity->id, 'x' => $p->x, 'y' => $p->y, 'z' => $p->z,
                'ax' => [$x->x, $x->z], 'az' => [$z->x, $z->z],
                'hx' => $activator->width * 0.5, 'hy' => $activator->height * 0.5, 'hz' => $activator->depth * 0.5,
                'group' => $activator->group, 'opens' => $activator->opens, 'blocks' => $activator->blocks, 'rigid' => false,
            ];
        }

        foreach ($world->query(RigidBody3D::class, BoxCollider3D::class, Transform3D::class) as $entity) {
            $collider = $entity->get(BoxCollider3D::class);
            if ($entity->get(RigidBody3D::class)->bodyType !== BodyType::Dynamic
                || $collider->isTrigger
                || $world->hasComponent($entity->id, GateActivator::class)
                || $world->hasComponent($entity->id, CharacterController3D::class)
            ) {
                continue;
            }
            $aabb = $collider->getWorldAABB($entity->get(Transform3D::class)->getWorldMatrix());
            $min = $aabb['min'];
            $max = $aabb['max'];
            $bodies[] = [
                'id' => $entity->id,
                'x' => ($min->x + $max->x) * 0.5, 'y' => ($min->y + $max->y) * 0.5, 'z' => ($min->z + $max->z) * 0.5,
                'ax' => [1.0, 0.0], 'az' => [0.0, 1.0],
                'hx' => ($max->x - $min->x) * 0.5, 'hy' => ($max->y - $min->y) * 0.5, 'hz' => ($max->z - $min->z) * 0.5,
                'group' => null, 'opens' => false, 'blocks' => true, 'rigid' => true,
            ];
        }

        return $bodies;
    }
}
