<?php

declare(strict_types=1);

namespace PHPolygon\Prefab\Door;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\RollerShutter;
use PHPolygon\Component\RollerShutterLeaf;
use PHPolygon\Component\Signals;
use PHPolygon\Component\Transform3D;
use PHPolygon\Geometry\RollerShutterMesh;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\Layout\Opening;
use PHPolygon\Scene\SceneBuilder;

/**
 * Fallgitter - a rigid grid of bars that slides up out of the opening (the leaf of a {@see RollerShutter} with
 * {@see RollerShutterLeaf::Portcullis}); same triggers, delays, locking, obstruction policies and treatment of bodies as the
 * roller gate, driven by {@see \PHPolygon\System\RollerShutterSystem}.
 *
 * One entity per gate and one draw: `<prefix>_Portcullis` (the leaf with its collider, the component and {@see Signals}). The
 * groove, the slot above the opening and the arch are the building's: a leaf raised all the way stands above the opening
 * (drawn unless `hideWhenOpen` is set through {@see configure()}). Material: `panel`.
 *
 * Like every door builder, {@see build()} takes the CENTRE of the opening; {@see buildAt()} takes a layout {@see Opening}.
 * The leaf's passage depth is its thickness (default 0.1 m: heavier than a curtain).
 */
class PortcullisBuilder extends AbstractDoorBuilder
{
    /** @var (\Closure(RollerShutter): void)|null */
    private ?\Closure $configure = null;

    public function __construct(
        float $width = 3.0,
        float $height = 3.5,
        float $thickness = 0.1,
        private readonly float $openSpeed = 0.8,
        private readonly ?float $closeSpeed = null,
        private readonly bool $restOpen = false,
        private readonly float $approachRadius = 2.5,
    ) {
        $this->width = $width;
        $this->height = $height;
        $this->thickness = $thickness;
    }

    /**
     * Set any further property of the component (bar spacing, spikes, delays, clearance, who opens it, what a closing gate does to
     * bodies ...) before the gate is built.
     *
     * @param \Closure(RollerShutter): void $configure
     */
    public function configure(\Closure $configure): static
    {
        $this->configure = $configure;
        return $this;
    }

    public function build(
        SceneBuilder $builder,
        Vec3 $position,
        Quaternion $rotation,
        DoorMaterials $materials,
    ): DoorResult {
        if (abs($rotation->x) > 0.001 || abs($rotation->z) > 0.001) {
            throw new \InvalidArgumentException('A portcullis turns about the vertical axis only.');
        }

        $gate = new RollerShutter($this->width, $this->height, $this->thickness, $this->openSpeed, $this->closeSpeed, $this->restOpen, $this->approachRadius);
        $gate->leaf = RollerShutterLeaf::Portcullis;
        if ($this->configure !== null) {
            ($this->configure)($gate);
        }
        if ($gate->width <= 0.0 || $gate->height <= 0.0 || $gate->thickness <= 0.0 || $gate->barWidth <= 0.0 || $gate->railHeight <= 0.0) {
            throw new \InvalidArgumentException('A portcullis needs a positive width, height, thickness, bar width and rail height.');
        }

        $floor = new Vec3($position->x, $position->y - $gate->height * 0.5, $position->z);
        $gate->lift = $gate->restOpen ? $gate->height : 0.0;
        $closed = $gate->height - $gate->lift;

        $leaf = $this->prefix . '_Portcullis';
        $builder->entity($leaf)
            ->with(new Transform3D(position: new Vec3($floor->x, $floor->y + $gate->lift, $floor->z), rotation: $rotation))
            ->with(new MeshRenderer(
                meshId: RollerShutterMesh::registerLeaf($gate),
                materialId: $materials->panel,
                visible: !($gate->restOpen && $gate->hideWhenOpen),
            ))
            ->with(new BoxCollider3D(
                size: new Vec3($gate->width, $closed, $gate->thickness),
                offset: new Vec3(0.0, $closed * 0.5, 0.0),
                isTrigger: $gate->restOpen,
            ))
            ->with($gate)
            ->with(new Signals());

        return new DoorResult(1, [$leaf]);
    }

    /** Fill an upright layout opening: passage along its normal, its own width and height. */
    public function buildAt(SceneBuilder $builder, Opening $opening, DoorMaterials $materials): DoorResult
    {
        if ($opening->up->y < 0.999) {
            throw new \InvalidArgumentException("Opening '{$opening->name}' is tilted; a portcullis stands upright.");
        }
        $sized = clone $this;
        $sized->width = $opening->width;
        $sized->height = $opening->height;
        $yaw = atan2($opening->normal->x, $opening->normal->z);

        return $sized->build(
            $builder,
            $opening->middle(),
            Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), $yaw),
            $materials,
        );
    }
}
