<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\Math\Vec3;

/**
 * Where a standing figure looks: the authored facing and the current one while it
 * turns to someone. Sits on the figure's root; the body parts are flat sibling
 * entities named "<entityPrefix>_<Part>". Yaw 0 = facing -Z.
 *
 * Pure state for {@see \PHPolygon\System\FigureFacingSystem}. Runtime only, not
 * serialised: whoever builds the figure attaches it, because anchor, prefix and
 * sole table exist only then.
 */
class FigureFacing extends AbstractComponent
{
    /** Authored facing the figure returns to. */
    public float $baseYaw = M_PI;

    /** Top body turn rate (rad/s). */
    public float $turnSpeed = 3.0;

    /** Current body facing. */
    public float $yaw = M_PI;

    /** Current head facing (may lead the body). */
    public float $headYaw = M_PI;

    /** Ground anchor the figure stands on and turns about. */
    public Vec3 $anchor;

    public string $entityPrefix = '';

    /** Beyond this distance the figure turns back although it is still addressed. */
    public float $lookRange = INF;

    /**
     * Ground under each shoe around the circle
     * ({@see \PHPolygon\Character\FigureStance::soleTable()}); empty = flat.
     *
     * @var list<array<int, float>>
     */
    public array $soleTable = [];

    /**
     * The sole heights at the base yaw the figure was built with.
     *
     * @var array<int, float>
     */
    public array $baseSoles = [];

    /**
     * Part name => entity id, filled by the system.
     *
     * @var array<string, int>
     */
    public array $partIds = [];

    /**
     * @param list<array<int, float>> $soleTable
     * @param array<int, float> $baseSoles
     */
    public function __construct(
        float $baseYaw = M_PI,
        ?Vec3 $anchor = null,
        string $entityPrefix = '',
        array $soleTable = [],
        array $baseSoles = [],
    ) {
        $this->baseYaw = $baseYaw;
        $this->yaw = $baseYaw;
        $this->headYaw = $baseYaw;
        $this->anchor = $anchor ?? new Vec3(0.0, 0.0, 0.0);
        $this->entityPrefix = $entityPrefix;
        $this->soleTable = $soleTable;
        $this->baseSoles = $baseSoles;
    }
}
