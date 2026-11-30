<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Rendering\Command\DrawMeshInstanced;

/**
 * Collects instances per mesh and material as flat column-major matrices (the
 * layout of {@see DrawMeshInstanced::flat()}) and emits one draw per pair, without
 * an object per instance. For props, crowds and traffic placed by position and
 * turn; an instance that needs a scale or a free matrix goes into its own command.
 *
 * Collect, then read {@see commands()}; the commands may be added to a render list
 * again in later frames as long as nothing moved.
 */
final class InstanceBatcher
{
    /** @var array<string, array{0: string, 1: string, 2: list<float>}> */
    private array $batches = [];

    /**
     * One instance at ($x, $y, $z), turned by $yaw about the up axis (the mesh's +Z
     * points to $yaw) and tilted by $pitch about its own X axis first: the matrix is
     * translation * rotationY($yaw) * rotationX($pitch). Angles in radians.
     */
    public function add(
        string $meshId,
        string $materialId,
        float $x,
        float $y,
        float $z,
        float $yaw = 0.0,
        float $pitch = 0.0,
    ): void {
        $key = "$meshId|$materialId";
        if (!isset($this->batches[$key])) {
            $this->batches[$key] = [$meshId, $materialId, []];
        }
        $c = cos($yaw);
        $s = sin($yaw);
        $cp = $pitch === 0.0 ? 1.0 : cos($pitch);
        $sp = $pitch === 0.0 ? 0.0 : sin($pitch);
        array_push(
            $this->batches[$key][2],
            $c, 0.0, -$s, 0.0,
            $s * $sp, $cp, $c * $sp, 0.0,
            $s * $cp, -$sp, $c * $cp, 0.0,
            $x, $y, $z, 1.0,
        );
    }

    /**
     * One draw per mesh and material, in the order each pair was first added.
     *
     * @param ?string $staticKey names a set of instances that stands still: the draws
     *     are static and the renderer uploads their matrices only when they change.
     *     The key must be unique per set ({@see DrawMeshInstanced::$staticKey}); the
     *     mesh and material are appended to it.
     * @param bool $castShadows as {@see DrawMeshInstanced::$castShadows}
     * @param ?BatchBounds $bounds one bound for every draw
     *     ({@see DrawMeshInstanced::$bounds}); null derives it per draw,
     *     BatchBounds::unbounded() keeps instances that surround the camera from
     *     being tested at all
     * @return list<DrawMeshInstanced>
     */
    public function commands(?string $staticKey = null, bool $castShadows = true, ?BatchBounds $bounds = null): array
    {
        $commands = [];
        foreach ($this->batches as $key => [$meshId, $materialId, $matrices]) {
            $commands[] = DrawMeshInstanced::flat(
                $meshId,
                $materialId,
                $matrices,
                intdiv(count($matrices), 16),
                isStatic: $staticKey !== null,
                staticKey: $staticKey === null ? null : "$staticKey|$key",
                castShadows: $castShadows,
                bounds: $bounds,
            );
        }

        return $commands;
    }
}
