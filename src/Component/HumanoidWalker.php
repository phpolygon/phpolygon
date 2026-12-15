<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * A walking humanoid figure: the root of flat child parts named
 * "<figure>_Leg_0" etc. that a {@see NavMeshAgent} moves.
 * {@see \PHPolygon\System\HumanoidWalkSystem} turns and animates it.
 */
#[Serializable]
#[Category('Animation')]
class HumanoidWalker extends AbstractComponent
{
    /** Stride phase advance in radians per metre walked. */
    #[Property]
    public float $strideRate;

    /** Speed at which the stride has its full amplitude. */
    #[Property]
    public float $walkSpeed;

    /**
     * Seconds a figure that has stopped takes to bring the stride amplitude from full to zero, i.e. to settle into its
     * stand pose (the phase stays where it stopped while it settles). 0 = at once.
     */
    #[Property]
    public float $settleSeconds = 0.25;

    /** Stride amplitude of the last frame, 0..1 (runtime). */
    #[Hidden]
    public float $amplitude = 0.0;

    /** Stride phase accumulator (runtime). */
    #[Hidden]
    public float $phase = 0.0;

    public function __construct(float $strideRate = 2.6, float $walkSpeed = 1.5)
    {
        $this->strideRate = $strideRate;
        $this->walkSpeed = $walkSpeed;
    }
}
