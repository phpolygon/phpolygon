<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\SlotStack;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\KeyedRandom;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\RenderCommandList;

/**
 * Draws the filled slots of every {@see SlotStack} as static instanced batches, one per material. The commands are built
 * once and re-sent until the stack or its place changes, so a full harbour costs a compare per stack. Register before
 * {@see Renderer3DSystem}.
 */
class SlotStackSystem extends AbstractSystem
{
    /** @var \WeakMap<SlotStack, array{matrix: Mat4, signature: string, commands: list<DrawMeshInstanced>}> */
    private \WeakMap $cache;

    private int $builds = 0;

    public function __construct(private readonly RenderCommandList $commandList)
    {
        $this->cache = new \WeakMap();
    }

    public function render(World $world): void
    {
        foreach ($world->query(SlotStack::class, Transform3D::class) as $entity) {
            $stack = $entity->get(SlotStack::class);
            $matrix = $entity->get(Transform3D::class)->worldMatrix;
            $signature = implode('|', [
                $stack->meshId, implode(',', $stack->materials), $stack->columns, $stack->rows, $stack->levels,
                $stack->slot->x, $stack->slot->y, $stack->slot->z, $stack->gap, $stack->filled(), $stack->seed, $stack->yawJitter,
            ]);
            $cached = $this->cache[$stack] ?? null;
            if ($cached === null || $cached['matrix'] !== $matrix || $cached['signature'] !== $signature) {
                $cached = ['matrix' => $matrix, 'signature' => $signature, 'commands' => $this->build($entity->id, $stack, $matrix)];
                $this->cache[$stack] = $cached;
            }
            foreach ($cached['commands'] as $command) {
                $this->commandList->add($command);
            }
        }
    }

    /** How often the commands of a stack were built (tests, profiles). */
    public function builds(): int
    {
        return $this->builds;
    }

    /** @return list<DrawMeshInstanced> */
    private function build(int $entityId, SlotStack $stack, Mat4 $matrix): array
    {
        $this->builds++;
        if ($stack->meshId === '' || $stack->materials === []) {
            return [];
        }
        $batches = [];
        $total = $stack->filled();
        for ($i = 0; $i < $total; $i++) {
            $material = $stack->materials[KeyedRandom::int("stack:{$stack->seed}:{$i}", count($stack->materials))];
            $at = $stack->slotPosition($i);
            $instance = $matrix->multiply(Mat4::translation($at->x, $at->y, $at->z));
            if ($stack->yawJitter !== 0.0) {
                $turn = deg2rad(KeyedRandom::between("stackyaw:{$stack->seed}:{$i}", -$stack->yawJitter, $stack->yawJitter));
                $instance = $instance->multiply(Mat4::rotationY($turn));
            }
            foreach ($instance->toArray() as $value) {
                $batches[$material][] = $value;
            }
        }
        $commands = [];
        foreach ($batches as $material => $flat) {
            $material = (string) $material;
            $commands[] = DrawMeshInstanced::flat(
                meshId: $stack->meshId,
                materialId: $material,
                flatMatrices: $flat,
                instanceCount: intdiv(count($flat), 16),
                isStatic: true,
                staticKey: "slotstack:{$entityId}:{$material}",
            );
        }

        return $commands;
    }
}
