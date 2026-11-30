<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * A part that travels while the demonstration of its {@see $key} runs: it stands at the rest pose
 * while the key is not reached and at the end pose once it is settled. Driven by
 * {@see \PHPolygon\System\StagedSceneSystem}, the SOLE WRITER of this entity's local
 * `Transform3D` position and rotation. A part made of several entities uses one mover each. The
 * system switches no collider of a mover.
 *
 * On the demonstration's clock it waits {@see $delay} seconds, then travels for {@see $duration}
 * seconds from rest through the {@see $waypoints} to the end. Each way point is
 * `[seconds, x, y, z]` ({@see waypoint()}), its seconds counted from the start of the
 * demonstration; two way points at one place make a pause. Between points the travel is linear.
 * The rotation turns evenly from rest to end over the whole travel.
 *
 * With {@see $repeats} a settled mover now and then replays quietly while the player is near:
 * along its path back to rest in {@see $repeatSeconds}, a pause of {@see $repeatPause}, and
 * forward again.
 */
#[Serializable]
#[Category('Staging')]
class StagedMover extends AbstractComponent
{
    #[Property]
    public string $key = '';

    /** Local rest position; null = where the entity was authored. */
    #[Property(editorHint: 'vec3')]
    public ?Vec3 $rest = null;

    /** Local end position; null = the rest position (a mover that only turns, or one its driver poses). */
    #[Property(editorHint: 'vec3')]
    public ?Vec3 $end = null;

    /** Local rest rotation; null = the rotation the entity was authored with. */
    #[Property(editorHint: 'quaternion')]
    public ?Quaternion $restRotation = null;

    /** Local end rotation; null = the rest rotation. */
    #[Property(editorHint: 'quaternion')]
    public ?Quaternion $endRotation = null;

    #[Property]
    public float $delay = 0.0;

    #[Property]
    public float $duration = 0.0;

    /** @var list<list<int|float>> `[seconds, x, y, z]` between rest and end, in time order */
    #[Property]
    public array $waypoints = [];

    #[Property]
    public bool $repeats = false;

    /** Seconds one way of the quiet repeat; 0 = {@see $duration}. */
    #[Property]
    public float $repeatSeconds = 0.0;

    #[Property]
    public float $repeatPause = 0.35;

    /** Id of a {@see \PHPolygon\Staging\StagedDriver} that may compute this mover's pose ('' = none). */
    #[Property]
    public string $driver = '';

    /** Free data for the driver; the engine gives it no meaning. */
    #[Property]
    public string $tag = '';

    /** Authored position, captured by the system before it first writes the transform. */
    #[Hidden]
    public ?Vec3 $authoredPosition = null;

    /** Authored rotation, captured likewise. */
    #[Hidden]
    public ?Quaternion $authoredRotation = null;

    /** @param list<list<int|float>> $waypoints */
    public function __construct(
        string $key = '',
        ?Vec3 $rest = null,
        ?Vec3 $end = null,
        ?Quaternion $restRotation = null,
        ?Quaternion $endRotation = null,
        float $delay = 0.0,
        float $duration = 0.0,
        array $waypoints = [],
        bool $repeats = false,
        float $repeatSeconds = 0.0,
        float $repeatPause = 0.35,
        string $driver = '',
        string $tag = '',
    ) {
        $this->key = $key;
        $this->rest = $rest;
        $this->end = $end;
        $this->restRotation = $restRotation;
        $this->endRotation = $endRotation;
        $this->delay = max(0.0, $delay);
        $this->duration = max(0.0, $duration);
        $this->waypoints = $waypoints;
        $this->repeats = $repeats;
        $this->repeatSeconds = max(0.0, $repeatSeconds);
        $this->repeatPause = max(0.0, $repeatPause);
        $this->driver = $driver;
        $this->tag = $tag;
    }

    /** @return list<float> a way point for {@see $waypoints} */
    public static function waypoint(float $seconds, Vec3 $position): array
    {
        return [$seconds, $position->x, $position->y, $position->z];
    }
}
