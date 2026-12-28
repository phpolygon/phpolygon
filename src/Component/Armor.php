<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * Opt-in damage mitigation for an entity with {@see Health}: every hit that
 * {@see \PHPolygon\System\DamageSystem::damage()} lands goes through it first.
 *
 * The protection is a share of the hit as it would land unarmored (rounded up)
 * and falls linearly with the condition.
 * The share is collected exactly over time: hit points are whole numbers, so
 * what a small hit does not give as a whole point is kept for the next one.
 *
 * The armor wears down only when {@see $wearPerDamage} is set; a game may as
 * well write {@see $condition} itself and read {@see $absorbed}. Nothing is ever
 * destroyed, and repairing is the game's rule.
 */
#[Serializable]
#[Category('Gameplay')]
class Armor extends AbstractComponent
{
    private const SCALE = 1000;

    /** Share of a hit kept off at full condition, 0 to 1. */
    #[Property]
    public float $absorption;

    /** Share kept off at condition 0. */
    #[Property]
    public float $minAbsorption;

    /** Current condition; higher is better. */
    #[Property]
    public int $condition;

    #[Property]
    public int $maxCondition;

    /** Condition lost per point of damage kept off; 0 = no wear of its own. */
    #[Property]
    public float $wearPerDamage;

    // --- runtime state ---

    /** Hits that reached the armor, whether or not any damage got through. */
    #[Hidden]
    public int $hits = 0;

    /** Damage kept off so far. */
    #[Hidden]
    public float $absorbed = 0.0;

    /** Share not yet taken off a hit, in thousandths of a hit point. */
    #[Hidden]
    public int $pending = 0;

    /** Wear not yet taken off the condition, in thousandths of a point. */
    #[Hidden]
    public int $wearPending = 0;

    public function __construct(
        float $absorption = 0.3,
        float $minAbsorption = 0.0,
        ?int $condition = null,
        int $maxCondition = 1000,
        float $wearPerDamage = 0.0,
    ) {
        $this->absorption = max(0.0, min(1.0, $absorption));
        $this->minAbsorption = max(0.0, min(1.0, $minAbsorption));
        $this->maxCondition = max(1, $maxCondition);
        $this->condition = $condition ?? $this->maxCondition;
        $this->wearPerDamage = max(0.0, $wearPerDamage);
    }

    /** Share the next hit loses at the current condition. */
    public function protection(): float
    {
        $state = max(0, min($this->maxCondition, $this->condition)) / $this->maxCondition;

        // Wearing down never makes an armor better.
        $worn = min($this->minAbsorption, $this->absorption);

        return $worn + ($this->absorption - $worn) * $state;
    }

    /**
     * A hit of $damage arrives: returns the whole hit points that get through.
     * Without protection that is the hit rounded up, as for an unarmored target.
     */
    public function absorb(float $damage): int
    {
        if ($damage <= 0.0) {
            return 0;
        }
        $whole = (int) ceil($damage);
        // Of the hit as it would land, so a fraction of a point is protected like a whole one.
        $share = $whole * $this->protection();

        $this->pending += (int) round($share * self::SCALE);
        $kept = min($whole, intdiv($this->pending, self::SCALE));
        $this->pending -= $kept * self::SCALE;

        $this->hits++;
        $this->absorbed += $share;
        if ($this->wearPerDamage > 0.0) {
            $this->wearPending += (int) round($share * $this->wearPerDamage * self::SCALE);
            $wear = intdiv($this->wearPending, self::SCALE);
            $this->wearPending -= $wear * self::SCALE;
            $this->condition = max(0, $this->condition - $wear);
        }

        return $whole - $kept;
    }
}
