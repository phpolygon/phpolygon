<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\EntityRef;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Vec3;
use PHPolygon\Transport\CraneCycle;

/**
 * An overhead crane (gantry, portal, dockside): bridge, trolley, hook and the load, moved by
 * {@see \PHPolygon\System\CraneSystem}. The game asks for jobs with {@see request()} (pick and drop places of the hook in the
 * crane's space: x along the beam, y height, z along the bridge's way) and hears when a load was lifted and delivered.
 *
 * The parts are the game's entities, nested: the bridge is a child of the crane (the system writes its z), the trolley a child
 * of the bridge (x), the hook a child of the trolley (y, relative to `$railHeight`, the trolley's height above the crane's
 * origin). Optional: a rope, a child of the trolley with a unit mesh, stretched from trolley to hook; a load, a child of
 * the hook, shown only while carrying. A part is found by its {@see CranePart} marker among the crane's descendants; the id
 * properties name one directly instead. Jobs are run-time state and are not saved.
 */
#[Serializable]
#[Category('Motion')]
class Crane extends AbstractComponent
{
    #[Property]
    #[EntityRef]
    public ?int $bridge = null;

    #[Property]
    #[EntityRef]
    public ?int $trolley = null;

    #[Property]
    #[EntityRef]
    public ?int $hook = null;

    #[Property]
    #[EntityRef]
    public ?int $rope = null;

    #[Property]
    #[EntityRef]
    public ?int $load = null;

    /** Height of the trolley above the crane's origin (m). */
    #[Property]
    public float $railHeight = 10.0;

    /** Hook height while travelling (m above the crane's origin). */
    #[Property]
    public float $safeHeight = 8.0;

    #[Property]
    public float $trolleySpeed = 2.0;

    #[Property]
    public float $bridgeSpeed = 1.5;

    #[Property]
    public float $hoistSpeed = 1.5;

    #[Property]
    public float $gripSeconds = 1.0;

    /** Where the hook is at the start. */
    #[Property]
    public Vec3 $position;

    /**
     * Waiting jobs.
     *
     * @var list<array{from: Vec3, to: Vec3, tag: string}>
     */
    #[Hidden]
    public array $jobs = [];

    #[Hidden]
    public ?CraneCycle $cycle = null;

    #[Hidden]
    public string $tag = '';

    /** Seconds into the current cycle. */
    #[Hidden]
    public float $time = 0.0;

    #[Hidden]
    public bool $carrying = false;

    #[Hidden]
    public bool $lifted = false;

    #[Hidden]
    public bool $delivered = false;

    public function __construct()
    {
        $this->position = new Vec3(0.0, 8.0, 0.0);
    }

    public function request(Vec3 $from, Vec3 $to, string $tag = ''): void
    {
        $this->jobs[] = ['from' => $from, 'to' => $to, 'tag' => $tag];
    }

    public function busy(): bool
    {
        return $this->cycle !== null || $this->jobs !== [];
    }
}
