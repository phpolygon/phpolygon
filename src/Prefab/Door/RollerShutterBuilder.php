<?php

declare(strict_types=1);

namespace PHPolygon\Prefab\Door;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\RollerShutter;
use PHPolygon\Component\Signals;
use PHPolygon\Component\Transform3D;
use PHPolygon\Geometry\RollerShutterMesh;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\Layout\Opening;
use PHPolygon\Scene\SceneBuilder;

/**
 * Rolltor — a curtain that rolls up into a drum above the opening. Needs
 * {@see \PHPolygon\System\RollerShutterSystem}.
 *
 * Two entities per gate, two draws: `<prefix>_Shutter` (the curtain with its collider,
 * {@see RollerShutter} and {@see Signals}) and `<prefix>_ShutterHousing` (drum casing
 * and, after {@see withFrame()}, the guide rails; no collider - the wall around the
 * opening carries that). Materials: `panel` = curtain, `frame` = housing.
 *
 * Like every door builder, {@see build()} takes the CENTRE of the opening;
 * {@see buildAt()} takes a layout {@see Opening}.
 */
class RollerShutterBuilder extends AbstractDoorBuilder
{
    /** @var (\Closure(RollerShutter): void)|null */
    private ?\Closure $configure = null;

    public function __construct(
        float $width = 4.0,
        float $height = 4.0,
        float $thickness = 0.06,
        private readonly float $openSpeed = 1.0,
        private readonly ?float $closeSpeed = null,
        private readonly bool $restOpen = false,
        private readonly float $approachRadius = 2.5,
    ) {
        $this->width = $width;
        $this->height = $height;
        $this->thickness = $thickness;
    }

    /**
     * Set any further property of the component (close delay, clearance, slat height, drum
     * size, who opens it ...) before the gate is built.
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
            throw new \InvalidArgumentException('A roller shutter turns about the vertical axis only.');
        }

        $shutter = new RollerShutter(
            $this->width,
            $this->height,
            $this->thickness,
            $this->openSpeed,
            $this->closeSpeed,
            $this->restOpen,
            $this->approachRadius,
        );
        if ($this->hasFrame) {
            $shutter->railWidth = $this->frameWidth;
            $shutter->railDepth = $this->frameDepth;
        }
        if ($this->configure !== null) {
            ($this->configure)($shutter);
        }
        self::assertSizes($shutter);

        $floor = new Vec3($position->x, $position->y - $shutter->height * 0.5, $position->z);
        $shutter->lift = $shutter->restOpen ? $shutter->height : 0.0;
        $closed = $shutter->height - $shutter->lift;
        $slats = RollerShutterMesh::slatCount($shutter->height, $shutter->slatHeight);

        $curtain = $this->prefix . '_Shutter';
        $builder->entity($curtain)
            ->with(new Transform3D(
                position: new Vec3($floor->x, $floor->y + $shutter->lift, $floor->z),
                rotation: $rotation,
            ))
            ->with(new MeshRenderer(
                meshId: RollerShutterMesh::registerCurtain($shutter, $slats),
                materialId: $materials->panel,
                visible: !$shutter->restOpen,
            ))
            ->with(new BoxCollider3D(
                size: new Vec3($shutter->width, $closed, $shutter->thickness),
                offset: new Vec3(0.0, $closed * 0.5, 0.0),
                isTrigger: $shutter->restOpen,
            ))
            ->with($shutter)
            ->with(new Signals());

        $housing = $this->prefix . '_ShutterHousing';
        $builder->entity($housing)
            ->with(new Transform3D(position: $floor, rotation: $rotation))
            ->with(new MeshRenderer(meshId: RollerShutterMesh::registerHousing($shutter), materialId: $materials->frame));

        return new DoorResult(2, [$curtain, $housing]);
    }

    /** Fill an upright layout opening: passage along its normal, its own width and height. */
    public function buildAt(SceneBuilder $builder, Opening $opening, DoorMaterials $materials): DoorResult
    {
        if ($opening->up->y < 0.999) {
            throw new \InvalidArgumentException("Opening '{$opening->name}' is tilted; a roller shutter stands upright.");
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

    private static function assertSizes(RollerShutter $shutter): void
    {
        if ($shutter->width <= 0.0 || $shutter->height <= 0.0 || $shutter->thickness <= 0.0 || $shutter->slatHeight <= 0.0) {
            throw new \InvalidArgumentException('A roller shutter needs a positive width, height, thickness and slat height.');
        }
        if ($shutter->drumHeight < $shutter->slatHeight || $shutter->drumDepth <= $shutter->thickness) {
            throw new \InvalidArgumentException('The drum has to hide the curtain: at least one slat high and deeper than the curtain.');
        }
    }
}
