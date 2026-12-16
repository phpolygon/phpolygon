<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * Grows a planted bed: the plants of the {@see FoliageInstances} on the same entity walk through the growth stages (bare,
 * sprouting, half, full, bloom) as {@see $progress} goes from 0 to 1. The game writes the progress (a task done, time passed);
 * {@see \PHPolygon\System\BedGrowthSystem} makes the plants follow it, a few at a time, so the bed does not switch as a whole.
 *
 * Each plant has its own lag derived from the seed (`$stagger` = how much of the run the latest one starts late), the shown
 * progress approaches the target at `$rate` per second, and a plant that moves up a stage "pops": its foliage grows in from a
 * smaller size over `$popSeconds` (off with reduced motion). The stage thresholds are on each plant's own progress.
 */
#[Serializable]
#[Category('Rendering')]
class BedGrowth extends AbstractComponent
{
    /** Target progress 0..1; the game writes it. */
    #[Property]
    public float $progress = 0.0;

    /** How fast the shown progress approaches the target (per second); 0 = at once. */
    #[Property]
    public float $rate = 0.25;

    /** 0..0.9: share of the run by which the latest plant lags the first. */
    #[Property]
    public float $stagger = 0.3;

    /** Seed of the plants' lags. */
    #[Property]
    public int $seed = 0;

    /** Own progress from which a plant is sprouting, half, full and in bloom (ascending, each > 0). */
    #[Property]
    public float $sproutAt = 0.01;

    #[Property]
    public float $halfAt = 0.35;

    #[Property]
    public float $fullAt = 0.7;

    /** 1.01 = never blooms. */
    #[Property]
    public float $bloomAt = 1.0;

    /** Seconds a plant takes to pop in after moving up a stage (0 = none) and the foliage scale it starts from. */
    #[Property]
    public float $popSeconds = 0.6;

    #[Property]
    public float $popFrom = 0.6;

    /** The progress the plants show now; -1 = not started: the first update takes the target at once. */
    #[Hidden]
    public float $shown = -1.0;

    /**
     * Instance index => seconds left of its pop.
     *
     * @var array<int, float>
     */
    #[Hidden]
    public array $popping = [];

    /** Plants the bed had at the last update; pops are per index, so a changed count ends them. */
    #[Hidden]
    public int $plantCount = 0;
}
