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

/**
 * The work cycle of a hauler: which job it drives, when it rests, whom it talks to. Sits on the LEAD root, the entity with the
 * {@see RouteFollower} (a cart, or a figure that carries on foot) and a {@see Signals}; a figure that walks with a cart is the
 * {@see $figureId} (it has a {@see HaulLink}). Driven by {@see \PHPolygon\System\HaulerBrainSystem}, which is the sole writer of the
 * follower's run channel, its route and stops and of the rest of the link; the jobs themselves ({@see \PHPolygon\Transport\HaulerJob})
 * come from the game by `$key`.
 *
 * What the game owns: the job list, which job a round takes ({@see \PHPolygon\System\HaulerBrainSystem}'s `$pick`), cargo and what
 * a stop does to the world. What the engine owns: the lap bookkeeping, swapping a job at the lap's end without a jump, the rest
 * pose, break pairing with a bounded wait, the conversation and the look-around while resting.
 */
#[Serializable]
#[Category('Gameplay')]
class HaulerBrain extends AbstractComponent
{
    /** Key the game's job list answers to (also the name partners use). */
    #[Property]
    public string $key = '';

    /** Key of the hauler whose breaks pair with this one's; '' = none. */
    #[Property]
    public string $partner = '';

    /** The figure that walks with a cart (it carries the {@see HaulLink}); null = the lead root is the figure. */
    #[Property]
    #[EntityRef]
    public ?int $figureId = null;

    /** Added to every route point of every job (the jobs are in a local space). */
    #[Property]
    public Vec3 $offset;

    /** Route clock (s) a job starts at when it is put on the follower at once (first tick, after a load). */
    #[Property]
    public float $startClock = 0.0;

    /** Whether the hauler works: false parks it (no clock, no jobs started, no rest). */
    #[Property]
    public bool $enabled = true;

    /** Finished laps; the job of the next one is picked from it. Saved, so a load goes on at the same round. */
    #[Property]
    public int $round = 0;

    /** The Signals channel the follower runs on (the system writes it). */
    #[Property]
    public string $runChannel = 'run';

    #[Hidden]
    public string $job = '';

    #[Hidden]
    public string $queued = '';

    #[Hidden]
    public ?int $lapsSeen = null;

    /** 0..1 how far the hauler has settled into its rest (eased). */
    #[Hidden]
    public float $rest = 0.0;

    /** Whether it stands at a rest stop of its job now. */
    #[Hidden]
    public bool $resting = false;

    /** Whether it is talking to its partner now. */
    #[Hidden]
    public bool $chatting = false;

    /** Seconds rested at this stop, waited for the partner, and talked so far. */
    #[Hidden]
    public float $restTime = 0.0;

    #[Hidden]
    public float $held = 0.0;

    #[Hidden]
    public float $chatTime = 0.0;

    public function __construct(string $key = '', string $partner = '', ?int $figureId = null, ?Vec3 $offset = null)
    {
        $this->key = $key;
        $this->partner = $partner;
        $this->figureId = $figureId;
        $this->offset = $offset ?? Vec3::zero();
    }
}
