<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Crane;
use PHPolygon\Component\CranePart;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Event\CraneDelivered;
use PHPolygon\Event\CraneLifted;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Math\Vec3;
use PHPolygon\Transport\CraneCycle;

/**
 * Runs the jobs of every {@see Crane} and places its parts. Register before {@see Transform3DSystem}. A load of a step longer
 * than a whole cycle is finished in one update, with both events in order.
 */
class CraneSystem extends AbstractSystem
{
    /** @var \WeakMap<Crane, array<string, int>> role => entity id found among the descendants */
    private \WeakMap $parts;

    public function __construct(private readonly ?EventDispatcher $events = null)
    {
        $this->parts = new \WeakMap();
    }

    public function update(World $world, float $dt): void
    {
        foreach ($world->query(Crane::class) as $entity) {
            $crane = $entity->get(Crane::class);
            $this->advance($entity->id, $crane, max(0.0, $dt));
            $this->place($world, $entity->id, $crane);
        }
    }

    private function advance(int $id, Crane $crane, float $dt): void
    {
        if ($crane->cycle === null) {
            $job = array_shift($crane->jobs);
            if ($job === null) {
                return;
            }
            $crane->cycle = new CraneCycle($crane->position, $job['from'], $job['to'], $crane->safeHeight, $crane->trolleySpeed, $crane->bridgeSpeed, $crane->hoistSpeed, $crane->gripSeconds);
            $crane->tag = $job['tag'];
            $crane->time = 0.0;
            $crane->carrying = false;
            $crane->lifted = false;
            $crane->delivered = false;
        }
        $cycle = $crane->cycle;
        $crane->time += $dt;
        $pose = $cycle->pose($crane->time);
        $crane->position = $pose['position'];
        $crane->carrying = $pose['carrying'];
        if (!$crane->lifted && $crane->time >= $cycle->liftedAt) {
            $crane->lifted = true;
            $this->events?->dispatch(new CraneLifted($id, $crane->tag));
        }
        if (!$crane->delivered && $crane->time >= $cycle->deliveredAt) {
            $crane->delivered = true;
            $this->events?->dispatch(new CraneDelivered($id, $crane->tag));
        }
        if ($crane->time >= $cycle->duration) {
            $crane->cycle = null;
            $crane->carrying = false;
        }
    }

    private function part(World $world, int $root, Crane $crane, ?int $named, string $role): ?int
    {
        if ($named !== null) {
            return $named;
        }
        $known = $this->parts[$crane] ?? null;
        if ($known === null || array_filter($known, static fn (int $id): bool => !$world->isAlive($id)) !== []) {
            $known = [];
            $this->collect($world, $root, $known);
            $this->parts[$crane] = $known;
        }

        return $known[$role] ?? null;
    }

    /** @param array<string, int> $found */
    private function collect(World $world, int $id, array &$found): void
    {
        $transform = $world->tryGetComponent($id, Transform3D::class);
        foreach ($transform instanceof Transform3D ? $transform->childEntityIds : [] as $child) {
            $part = $world->tryGetComponent($child, CranePart::class);
            if ($part instanceof CranePart) {
                $found[$part->role] ??= $child;
            }
            $this->collect($world, $child, $found);
        }
    }

    private function place(World $world, int $root, Crane $crane): void
    {
        $bridge = $this->part($world, $root, $crane, $crane->bridge, CranePart::BRIDGE);
        $trolley = $this->part($world, $root, $crane, $crane->trolley, CranePart::TROLLEY);
        $hook = $this->part($world, $root, $crane, $crane->hook, CranePart::HOOK);
        $rope = $this->part($world, $root, $crane, $crane->rope, CranePart::ROPE);
        $load = $this->part($world, $root, $crane, $crane->load, CranePart::LOAD);
        $at = $crane->position;
        $drop = $at->y - $crane->railHeight;
        $this->move($world, $bridge, static fn (Vec3 $p): Vec3 => new Vec3($p->x, $p->y, $at->z));
        $this->move($world, $trolley, static fn (Vec3 $p): Vec3 => new Vec3($at->x, $p->y, $p->z));
        $this->move($world, $hook, static fn (Vec3 $p): Vec3 => new Vec3($p->x, $drop, $p->z));
        if ($rope !== null && $world->isAlive($rope)) {
            $transform = $world->tryGetComponent($rope, Transform3D::class);
            if ($transform instanceof Transform3D) {
                $length = max(0.001, -$drop);
                $p = $transform->position;
                if (abs($transform->scale->y - $length) > 1e-6 || abs($p->y + $length / 2) > 1e-6) {
                    $transform->position = new Vec3($p->x, -$length / 2, $p->z);
                    $transform->scale = new Vec3($transform->scale->x, $length, $transform->scale->z);
                }
            }
        }
        if ($load !== null && $world->isAlive($load)) {
            $renderer = $world->tryGetComponent($load, MeshRenderer::class);
            if ($renderer instanceof MeshRenderer && $renderer->visible !== $crane->carrying) {
                $renderer->visible = $crane->carrying;
            }
        }
    }

    /** @param \Closure(Vec3): Vec3 $to */
    private function move(World $world, ?int $id, \Closure $to): void
    {
        if ($id === null || !$world->isAlive($id)) {
            return;
        }
        $transform = $world->tryGetComponent($id, Transform3D::class);
        if (!$transform instanceof Transform3D) {
            return;
        }
        $next = $to($transform->position);
        $p = $transform->position;
        if ($next->x !== $p->x || $next->y !== $p->y || $next->z !== $p->z) {
            $transform->position = $next;
        }
    }
}
