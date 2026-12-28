<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/** The order in which a {@see WaypointPatrol} visits its points. */
enum PatrolOrder: string
{
    case Loop = 'loop';
    case PingPong = 'pingpong';
    case Random = 'random';
}

/**
 * A walker's round over way points, alone or as a group, moved through its {@see NavMeshAgent} by
 * {@see \PHPolygon\System\WaypointPatrolSystem}. Not to be confused with {@see Patrol}, the one-axis oscillation.
 *
 * Entities with the same non-empty `$group` walk together: the living, unalarmed member with the lowest `$slot`
 * leads and its route counts; the others keep a formation place beside it, and the group goes on once all have
 * arrived. An entity with an {@see Awareness} (or {@see Perception}) that noticed something, or with `$paused`,
 * is left alone until it calms down.
 */
#[Serializable]
#[Category('Navigation')]
class WaypointPatrol extends AbstractComponent
{
    /** @var list<float> flat x, y, z per point; empty for a follower of a group */
    #[Property]
    public array $points = [];

    /** @var list<float> seconds to stand at each point (missing = 0) */
    #[Property]
    public array $waits = [];

    /** @var list<string> meeting name per point ('' or missing = none): wait there for another patrol at a point of the same name */
    #[Property]
    public array $meetings = [];

    #[Property]
    public PatrolOrder $mode = PatrolOrder::Loop;

    /** Walking speed while patrolling; 0 = the agent's own. */
    #[Property]
    public float $speed = 0.0;

    /** Entities with the same name walk together; '' = alone. */
    #[Property]
    public string $group = '';

    /** Place in the group: the lowest leads. */
    #[Property]
    public int $slot = 0;

    /** Distance between the members of a group. */
    #[Property]
    public float $spacing = 1.5;

    /** A point counts as reached within this distance (XZ). */
    #[Property]
    public float $arriveRadius = 0.6;

    /** A group goes on after this many seconds even when somebody has not arrived; 0 = waits for all. */
    #[Property]
    public float $regroupAfter = 10.0;

    /** Seconds two patrols stand together once they met. */
    #[Property]
    public float $meetSeconds = 4.0;

    /** Seconds to wait for the other patrol before going on; 0 = until it comes. */
    #[Property]
    public float $meetTimeout = 0.0;

    /** Exchange routes after meeting when both set this: the way a post is relieved. */
    #[Property]
    public bool $swapOnMeeting = false;

    /** Seed of {@see PatrolOrder::Random}. */
    #[Property]
    public int $seed = 0;

    // --- runtime state ---

    /** Set by the game to take the walker off its round. */
    #[Hidden]
    public bool $paused = false;

    /** Index of the point walked to. */
    #[Hidden]
    public int $index = 0;

    #[Hidden]
    public int $direction = 1;

    /** How many points were chosen at random: the seed of the next choice. */
    #[Hidden]
    public int $choices = 0;

    /** Seconds spent walking to the current point since the first member got there. */
    #[Hidden]
    public float $regroupTime = 0.0;

    /** Seconds left standing at the current point; negative = not there yet. */
    #[Hidden]
    public float $waitLeft = -1.0;

    /** Seconds waited for the other patrol of a meeting. */
    #[Hidden]
    public float $meetWaited = 0.0;

    /** Seconds left together with the patrol that was met; negative = not met. */
    #[Hidden]
    public float $meetLeft = -1.0;

    /** Whether the system is moving this entity right now. */
    #[Hidden]
    public bool $walking = false;

    /** The agent's own speed, put back when the patrol lets go. */
    #[Hidden]
    public ?float $agentSpeed = null;

    /** Seconds until the way may be asked for again. */
    #[Hidden]
    public float $askAgainIn = 0.0;

    /**
     * @param list<float> $points
     * @param list<float> $waits
     * @param list<string> $meetings
     */
    public function __construct(
        array $points = [],
        array $waits = [],
        array $meetings = [],
        PatrolOrder $mode = PatrolOrder::Loop,
        float $speed = 0.0,
        string $group = '',
        int $slot = 0,
        float $spacing = 1.5,
        float $meetSeconds = 4.0,
        float $meetTimeout = 0.0,
        bool $swapOnMeeting = false,
        int $seed = 0,
    ) {
        $this->points = $points;
        $this->waits = $waits;
        $this->meetings = $meetings;
        $this->mode = $mode;
        $this->speed = $speed;
        $this->group = $group;
        $this->slot = $slot;
        $this->spacing = $spacing;
        $this->meetSeconds = $meetSeconds;
        $this->meetTimeout = $meetTimeout;
        $this->swapOnMeeting = $swapOnMeeting;
        $this->seed = $seed;
    }

    public function pointCount(): int
    {
        return intdiv(count($this->points), 3);
    }
}
