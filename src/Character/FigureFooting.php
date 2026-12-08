<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Component\Transform3D;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * What {@see \PHPolygon\System\HumanoidWalkSystem} remembers about one figure
 * between frames. A plain record owned by the system, not a component.
 *
 * @internal
 */
final class FigureFooting
{
    /** @var array<string, array{0: Vec3, 1: Quaternion}>|null last solved limb pose, by part name */
    public ?array $pose = null;

    /** @var array<string, Transform3D>|null the posed parts' transforms, by part name */
    public ?array $children = null;

    /** @var array{0: float, 1: float, 2: float, 3: float}|null sample x, z, gradient x, z */
    public ?array $gradient = null;

    /** @var array<int, array{0: float, 1: float, 2: float}> foot index => sample x, z, floor y */
    public array $feet = [];
}
