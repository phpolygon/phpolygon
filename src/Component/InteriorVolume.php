<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Range;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Vec3;

/**
 * A room the sun does not reach: inside this box (centred on the entity, turned with
 * its yaw) the mesh shader drops the direct sun and most of the sky reflection, so
 * daylight does not leak through a thin roof or walls the shadow cascades miss. The
 * room's own lamps and the ambient stay. {@see \PHPolygon\System\InteriorVolumeSystem}
 * hands the four nearest to the camera to the shader.
 *
 * With {@see $blocksSky} the room is cut off from the sky entirely: no sky ambient, no
 * sky reflection, and the sun's shadow map no longer dims its ambient.
 */
#[Serializable]
#[Category('Lighting')]
class InteriorVolume extends AbstractComponent
{
    #[Property]
    public Vec3 $halfExtents;

    /** 1 = no sun at all inside, 0 = no effect. */
    #[Property]
    #[Range(min: 0, max: 1)]
    public float $strength = 1.0;

    /**
     * Cut the sky off inside (opt-in, scaled by $strength, same 0.5 m soft edge): a
     * {@see \PHPolygon\Rendering\Command\SetSkyAmbient} ambient gives way to the flat
     * SetAmbientLight one, reflections of the sky cube (or the sky tint) give way to a
     * reflection of that ambient at full weight, and the sun reaches neither the ambient,
     * the clearcoat nor the figure rim. This holds for whatever cube is bound, a baked
     * `reflection_probe` included (it is the scene's one environment, not a capture per room).
     */
    #[Property]
    public bool $blocksSky = false;
    // Rain: ANY interior volume is dry inside (RainShowerSystem, the mesh shader's
    // rainSoak), whatever its strength; the strength only scales the light mask.

    public function __construct(?Vec3 $halfExtents = null, float $strength = 1.0, bool $blocksSky = false)
    {
        $this->halfExtents = $halfExtents ?? new Vec3(1.0, 1.0, 1.0);
        $this->strength = $strength;
        $this->blocksSky = $blocksSky;
    }
}
