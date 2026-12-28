<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Vec3;

/** How much an {@see Awareness} knows about its opponents. */
enum AwarenessState: string
{
    /** Nothing going on. */
    case Unaware = 'unaware';
    /** Something was noticed, not yet enough for the alarm: worth a look at the last known position. */
    case Suspicious = 'suspicious';
    /** Knows about an opponent right now. */
    case Alerted = 'alerted';
    /** Knew about one and lost it: the last known position is all there is. */
    case Searching = 'searching';
}

/**
 * Senses with a memory, the successor of {@see Perception} for games that want suspicion, searching and forgetting:
 * a sight cone, hearing of noises, the last known position of an opponent and the time until the alarm is over.
 * Needs a {@see Health} (the team) and a {@see Transform3D}; {@see \PHPolygon\System\AwarenessSystem} drives it.
 * What an entity does in each state is the game's business.
 *
 * Positions are taken as they are; `$eyeHeight` is added to the own position, opponents are looked at where their
 * transform is. The entity looks along its local +Z, `$yawOffset` corrects other models.
 */
#[Serializable]
#[Category('Gameplay')]
class Awareness extends AbstractComponent
{
    /** Opponents in the cone are seen up to this distance; 0 = blind. */
    #[Property]
    public float $sightRange;

    /** Full opening angle of the sight cone in degrees (horizontal). */
    #[Property]
    public float $fieldOfView;

    /** Full opening angle while alerted or searching. */
    #[Property]
    public float $alertFieldOfView = 360.0;

    /** Opponents this close are noticed at once, whatever the facing and the walls; 0 = off. */
    #[Property]
    public float $proximityRange = 0.0;

    #[Property]
    public float $eyeHeight = 0.5;

    /** Radians to subtract from the transform's yaw to get the viewing direction. */
    #[Property]
    public float $yawOffset = 0.0;

    /** Suspicion per second for an opponent right in front; the alarm is at 1. */
    #[Property]
    public float $nearGain;

    /** Suspicion per second for one at the end of the sight range; linear in between. */
    #[Property]
    public float $farGain;

    /** Suspicion from which the entity is {@see AwarenessState::Suspicious}. */
    #[Property]
    public float $investigateAt;

    /** Suspicion lost per second while nothing is noticed, before an alarm. */
    #[Property]
    public float $suspicionDecay;

    /** Seconds without contact until an alarm turns into a search. */
    #[Property]
    public float $loseSightAfter;

    /** Seconds without contact until the alarm is forgotten; 0 or less = never. */
    #[Property]
    public float $forgetAfter;

    /** Factor on the radius of noises; 0 = deaf. */
    #[Property]
    public float $hearing;

    /** Allies this close learn what this one knows; 0 = keeps it to itself. */
    #[Property]
    public float $callRadius;

    // --- runtime state ---

    #[Hidden]
    public AwarenessState $state = AwarenessState::Unaware;

    #[Hidden]
    public float $suspicion = 0.0;

    #[Hidden]
    public ?Vec3 $lastKnownPosition = null;

    /** Entity id of the opponent seen last. */
    #[Hidden]
    public ?int $targetId = null;

    /** Whether an opponent is in view right now. */
    #[Hidden]
    public bool $seesTarget = false;

    /** Seconds since the last contact. */
    #[Hidden]
    public float $sinceContact = 0.0;

    /** Hit points at the last look, to notice damage. */
    #[Hidden]
    public ?int $knownHp = null;

    /** Hits on its {@see Armor} at the last look, to notice the ones held back completely. */
    #[Hidden]
    public int $knownArmorHits = 0;

    public function __construct(
        float $sightRange = 25.0,
        float $fieldOfView = 120.0,
        float $nearGain = 4.0,
        float $farGain = 1.0,
        float $investigateAt = 0.35,
        float $suspicionDecay = 0.2,
        float $loseSightAfter = 3.0,
        float $forgetAfter = 0.0,
        float $hearing = 1.0,
        float $callRadius = 0.0,
    ) {
        $this->sightRange = $sightRange;
        $this->fieldOfView = $fieldOfView;
        $this->nearGain = $nearGain;
        $this->farGain = $farGain;
        $this->investigateAt = $investigateAt;
        $this->suspicionDecay = $suspicionDecay;
        $this->loseSightAfter = $loseSightAfter;
        $this->forgetAfter = $forgetAfter;
        $this->hearing = $hearing;
        $this->callRadius = $callRadius;
    }

    /** Whether there is an alarm: alerted or still searching. */
    public function isAlarmed(): bool
    {
        return $this->state === AwarenessState::Alerted || $this->state === AwarenessState::Searching;
    }

    /** Forget everything at once, e.g. at a checkpoint. */
    public function reset(): void
    {
        $this->state = AwarenessState::Unaware;
        $this->suspicion = 0.0;
        $this->lastKnownPosition = null;
        $this->targetId = null;
        $this->seesTarget = false;
        $this->sinceContact = 0.0;
        $this->knownHp = null;
        $this->knownArmorHits = 0;
    }
}
