<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Crane;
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
    public function __construct(private readonly ?EventDispatcher $events = null) {}

    public function update(World $world, float $dt): void
    {
        foreach ($world->query(Crane::class) as $entity) {
            $crane = $entity->get(Crane::class);
            $this->advance($entity->id, $crane, max(0.0, $dt));
            $this->place($world, $crane);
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
            $crane->delivered = false;
        }
        $cycle = $crane->cycle;
        $was = $crane->time;
        $crane->time += $dt;
        $pose = $cycle->pose($crane->time);
        $crane->position = $pose['position'];
        $crane->carrying = $pose['carrying'];
        if ($was < $cycle->liftedAt && $crane->time >= $cycle->liftedAt) {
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

    private function place(World $world, Crane $crane): void
    {
        $at = $crane->position;
        $drop = $at->y - $crane->railHeight;
        $this->move($world, $crane->bridge, static fn (Vec3 $p): Vec3 => new Vec3($p->x, $p->y, $at->z));
        $this->move($world, $crane->trolley, static fn (Vec3 $p): Vec3 => new Vec3($at->x, $p->y, $p->z));
        $this->move($world, $crane->hook, static fn (Vec3 $p): Vec3 => new Vec3($p->x, $drop, $p->z));
        if ($crane->rope !== null && $world->isAlive($crane->rope)) {
            $transform = $world->tryGetComponent($crane->rope, Transform3D::class);
            if ($transform instanceof Transform3D) {
                $length = max(0.001, -$drop);
                $p = $transform->position;
                if (abs($transform->scale->y - $length) > 1e-6 || abs($p->y + $length / 2) > 1e-6) {
                    $transform->position = new Vec3($p->x, -$length / 2, $p->z);
                    $transform->scale = new Vec3($transform->scale->x, $length, $transform->scale->z);
                }
            }
        }
        if ($crane->load !== null && $world->isAlive($crane->load)) {
            $renderer = $world->tryGetComponent($crane->load, MeshRenderer::class);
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
