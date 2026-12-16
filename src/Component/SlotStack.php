<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\KeyedRandom;
use PHPolygon\Math\Vec3;

/**
 * A stack of equal things in a grid of slots (containers on a quay, pallets, crates): `count` of them are filled, level by
 * level from the bottom, row by row, so the last one filled is always on top and free to take. The game changes `$count` (a
 * crane delivers or takes one); {@see \PHPolygon\System\SlotStackSystem} draws the filled slots instanced, one batch per
 * material.
 *
 * The grid starts at the entity's origin (its Transform3D): columns along +X, rows along +Z, levels up. The mesh is centred on
 * the slot, like a box.
 */
#[Serializable]
#[Category('Rendering')]
class SlotStack extends AbstractComponent
{
    #[Property]
    public string $meshId = '';

    /**
     * Materials to pick from per slot (seeded), so the stack is not one colour.
     *
     * @var list<string>
     */
    #[Property]
    public array $materials = [];

    #[Property]
    public int $columns = 4;

    #[Property]
    public int $rows = 2;

    #[Property]
    public int $levels = 3;

    /** Size of a slot (m): width (x), height (y), depth (z). */
    #[Property]
    public Vec3 $slot;

    /** Space between neighbouring slots along x and z (m). */
    #[Property]
    public float $gap = 0.1;

    /** Filled slots, 0 .. {@see capacity()}. */
    #[Property]
    public int $count = 0;

    #[Property]
    public int $seed = 0;

    /** Random turn of each thing about the vertical axis, up to this many degrees either way. */
    #[Property]
    public float $yawJitter = 0.0;

    public function __construct(string $meshId = '', ?Vec3 $slot = null)
    {
        $this->meshId = $meshId;
        $this->slot = $slot ?? new Vec3(6.06, 2.59, 2.44);
    }

    public function capacity(): int
    {
        return max(0, $this->columns) * max(0, $this->rows) * max(0, $this->levels);
    }

    public function filled(): int
    {
        return max(0, min($this->count, $this->capacity()));
    }

    /** Centre of slot $index (0 = first of the bottom level) in the entity's local space. */
    public function slotPosition(int $index): Vec3
    {
        $perLevel = max(1, $this->columns * $this->rows);
        $column = $index % max(1, $this->columns);
        $row = intdiv($index % $perLevel, max(1, $this->columns));
        $level = intdiv($index, $perLevel);

        return new Vec3(
            $column * ($this->slot->x + $this->gap) + $this->slot->x / 2,
            $level * $this->slot->y + $this->slot->y / 2,
            $row * ($this->slot->z + $this->gap) + $this->slot->z / 2,
        );
    }

    /**
     * Material of the thing in slot $index: it belongs to the slot, not to what was carried there. A crane load takes it
     * from here (the slot it is lifted from or set down in); '' without materials.
     */
    public function materialAt(int $index): string
    {
        return $this->materials === [] ? '' : $this->materials[KeyedRandom::int("stack:{$this->seed}:{$index}", count($this->materials))];
    }

    /** Fill the next slot; returns its index, or null when full. */
    public function push(): ?int
    {
        $at = $this->filled();
        if ($at >= $this->capacity()) {
            return null;
        }
        $this->count = $at + 1;

        return $at;
    }

    /** Empty the top slot; returns its index, or null when empty. */
    public function pop(): ?int
    {
        $at = $this->filled() - 1;
        if ($at < 0) {
            return null;
        }
        $this->count = $at;

        return $at;
    }
}
