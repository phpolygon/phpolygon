<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Vec3;

/**
 * One animal of a herd: it stands and grazes, then walks to another spot of its pasture and grazes there, keeping its
 * distance from the others and moving away from what frightens it. {@see \PHPolygon\System\HerdSystem} moves it (position
 * and yaw of the entity's {@see Transform3D}; the model looks along its local +Z, `$yawOffset` turns other models).
 *
 * The pasture is a circle around `$home`; animals with the same `$herd` tend to stay together (`$cohesion` 0 = each for
 * itself, 1 = new spots right next to the herd's middle).
 */
#[Serializable]
#[Category('Motion')]
class Grazer extends AbstractComponent
{
    public const string GRAZING = 'grazing';
    public const string WALKING = 'walking';
    public const string FLEEING = 'fleeing';

    #[Property]
    public string $herd = '';

    /** Centre of the pasture (XZ); null = where the animal stands at its first update. */
    #[Property]
    public ?Vec3 $home = null;

    /** Radius of the pasture around the home (m). */
    #[Property]
    public float $radius = 8.0;

    /** Walking speed (m/s). */
    #[Property]
    public float $speed = 0.6;

    /** Speed while fleeing = speed × this. */
    #[Property]
    public float $fleeSpeed = 3.0;

    /** A threat closer than this sends the animal away (m); 0 = never. */
    #[Property]
    public float $fleeRadius = 0.0;

    /** Shortest and longest time grazing at one spot (s). */
    #[Property]
    public float $grazeMin = 4.0;

    #[Property]
    public float $grazeMax = 12.0;

    /** Distance it keeps to other animals (m). */
    #[Property]
    public float $spacing = 1.2;

    /** 0..1: how much new spots are pulled toward the herd's middle. */
    #[Property]
    public float $cohesion = 0.4;

    /** Turn rate (radians/s). */
    #[Property]
    public float $turnRate = 2.5;

    #[Property]
    public float $yawOffset = 0.0;

    #[Property]
    public int $seed = 0;

    /** Clips of a {@see PosePlayer} on the same entity; '' = none. */
    #[Property]
    public string $grazeClip = '';

    #[Property]
    public string $walkClip = '';

    /** What it is doing: {@see GRAZING}, {@see WALKING} or {@see FLEEING}. */
    #[Hidden]
    public string $state = self::GRAZING;

    /** Seconds in the current state. */
    #[Hidden]
    public float $time = 0.0;

    /** Seconds it keeps grazing at this spot. */
    #[Hidden]
    public float $graze = -1.0;

    #[Hidden]
    public ?Vec3 $target = null;

    /** Yaw (radians) it faces. */
    #[Hidden]
    public ?float $yaw = null;

    /** How many spots it has chosen: the seed of the next choice. */
    #[Hidden]
    public int $choices = 0;
}
