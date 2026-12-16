<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\SlotStack;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\SlotStackSystem;
use PHPUnit\Framework\TestCase;

final class SlotStackSystemTest extends TestCase
{
    /** @return list<DrawMeshInstanced> */
    private static function draws(RenderCommandList $list): array
    {
        $out = [];
        foreach ($list->getCommands() as $command) {
            if ($command instanceof DrawMeshInstanced) {
                $out[] = $command;
            }
        }

        return $out;
    }

    public function testSlotsFillLevelByLevelAndTheTopOneIsTaken(): void
    {
        $stack = new SlotStack('box', new Vec3(2.0, 1.0, 1.0));
        $stack->columns = 3;
        $stack->rows = 2;
        $stack->levels = 2;
        $stack->gap = 0.5;
        self::assertSame(12, $stack->capacity());
        self::assertSame(0, $stack->push());
        self::assertSame(1, $stack->push());
        self::assertEquals(new Vec3(3.5, 0.5, 0.5), $stack->slotPosition(1));
        self::assertEquals(new Vec3(1.0, 0.5, 2.0), $stack->slotPosition(3), 'second row');
        self::assertEquals(new Vec3(1.0, 1.5, 0.5), $stack->slotPosition(6), 'second level');
        self::assertSame(1, $stack->pop());
        self::assertSame(1, $stack->count);
        $stack->count = 99;
        self::assertSame(12, $stack->filled());
        self::assertNull($stack->push());
    }

    public function testTheFilledSlotsAreOneBatchPerMaterialAndCachedUntilSomethingChanges(): void
    {
        $world = new World();
        $list = new RenderCommandList();
        $system = new SlotStackSystem($list);
        $world->addSystem($system);
        $stack = new SlotStack('box', new Vec3(2.0, 1.0, 1.0));
        $stack->materials = ['red', 'blue', 'green'];
        $stack->count = 18;
        $transform = new Transform3D(new Vec3(100.0, 0.0, 50.0));
        $world->createEntity()->attach($transform)->attach($stack);

        $world->render();
        $draws = self::draws($list);
        self::assertSame(18, array_sum(array_map(static fn (DrawMeshInstanced $d): int => $d->instanceCount, $draws)));
        self::assertGreaterThan(1, count($draws));
        self::assertLessThanOrEqual(3, count($draws));
        $perMaterial = [];
        for ($i = 0; $i < 18; $i++) {
            $perMaterial[$stack->materialAt($i)] = ($perMaterial[$stack->materialAt($i)] ?? 0) + 1;
        }
        foreach ($draws as $draw) {
            self::assertSame($perMaterial[$draw->materialId], $draw->instanceCount, 'the game can ask for the colour of a slot');
        }
        $first = $draws[0]->flatMatrices;
        self::assertEqualsWithDelta(100.0, $first[12] - fmod($first[12] - 100.0, 2.1), 2.1, 'placed by the entity');
        self::assertGreaterThanOrEqual(50.0, $first[14]);

        $list->clear();
        $world->render();
        self::assertSame(1, $system->builds(), 'nothing changed');
        self::assertSame($draws[0], self::draws($list)[0]);

        $stack->push();
        $list->clear();
        $world->render();
        self::assertSame(2, $system->builds());
        self::assertSame(19, array_sum(array_map(static fn (DrawMeshInstanced $d): int => $d->instanceCount, self::draws($list))));

        $transform->position = new Vec3(0.0, 0.0, 0.0);
        $world->update(1 / 60);
        $list->clear();
        $world->render();
        self::assertGreaterThanOrEqual(2, $system->builds());
        $stack->count = 0;
        $list->clear();
        $world->render();
        self::assertSame([], self::draws($list));
    }

    public function testItSurvivesTheSerializer(): void
    {
        $stack = new SlotStack('container', new Vec3(6.0, 2.6, 2.4));
        $stack->materials = ['a', 'b'];
        $stack->count = 5;
        $serializer = new AttributeSerializer();
        $back = $serializer->fromArray($serializer->toArray($stack), SlotStack::class);
        self::assertInstanceOf(SlotStack::class, $back);
        self::assertSame(['a', 'b'], $back->materials);
        self::assertSame(5, $back->count);
        self::assertSame(2.6, $back->slot->y);
    }
}
