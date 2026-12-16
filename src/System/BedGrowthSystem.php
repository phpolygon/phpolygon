<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\BedGrowth;
use PHPolygon\Component\FoliageInstances;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\KeyedRandom;
use PHPolygon\Rendering\Effects\EffectRegistry;
use PHPolygon\Vegetation\GrowthStage;

/**
 * Makes the plants of every {@see BedGrowth} follow its progress: stages per plant with its own lag, a pop when a plant moves
 * up a stage. Writes only what changed (a stage or a leaf scale, which bumps the instances' version), so a bed that stands
 * still costs a compare per plant. Register before {@see FoliageInstanceSystem}.
 *
 * Reduced motion (by default the effect register's setting) shows the stages at once, without the pop.
 */
class BedGrowthSystem extends AbstractSystem
{
    /** @param (\Closure(): bool)|null $reducedMotion default: {@see EffectRegistry::reducedMotion()} */
    public function __construct(private readonly ?\Closure $reducedMotion = null) {}

    public function update(World $world, float $dt): void
    {
        $still = $this->reducedMotion !== null ? ($this->reducedMotion)() : EffectRegistry::reducedMotion();
        foreach ($world->query(BedGrowth::class, FoliageInstances::class) as $entity) {
            $this->grow($entity->get(BedGrowth::class), $entity->get(FoliageInstances::class), $dt, $still);
        }
    }

    /** The stage a plant with own progress $p shows. */
    public static function stageFor(BedGrowth $bed, float $p): GrowthStage
    {
        return match (true) {
            $p >= $bed->bloomAt => GrowthStage::Bloom,
            $p >= $bed->fullAt => GrowthStage::Full,
            $p >= $bed->halfAt => GrowthStage::Half,
            $p >= $bed->sproutAt => GrowthStage::Sprouting,
            default => GrowthStage::Bare,
        };
    }

    /** Own progress of plant $index for the bed's shown progress. */
    public static function plantProgress(BedGrowth $bed, int $index, float $shown): float
    {
        $stagger = max(0.0, min(0.9, $bed->stagger));
        $lag = $stagger * (KeyedRandom::int("bed:{$bed->seed}:{$index}", 1000) / 999.0);

        return max(0.0, min(1.0, ($shown - $lag) / (1.0 - $stagger)));
    }

    private function grow(BedGrowth $bed, FoliageInstances $plants, float $dt, bool $still): void
    {
        $target = max(0.0, min(1.0, $bed->progress));
        $first = $bed->shown < 0.0;
        if ($first || $bed->rate <= 0.0 || $still) {
            $bed->shown = $target;
        } else {
            $step = $bed->rate * $dt;
            $bed->shown = $bed->shown < $target ? min($target, $bed->shown + $step) : max($target, $bed->shown - $step);
        }
        $count = $plants->count();
        if ($count !== $bed->plantCount) {
            // Pops are keyed by instance index: after a plant was added or removed they would hit other plants.
            if ($bed->popping !== []) {
                $plants->setLeafScaleAll(1.0);
            }
            $bed->popping = [];
            $bed->plantCount = $count;
        }
        for ($i = 0; $i < $count; $i++) {
            $stage = self::stageFor($bed, self::plantProgress($bed, $i, $bed->shown));
            $was = $plants->stage($i);
            if ($was !== $stage) {
                $plants->setStage($i, $stage);
                if (!$first && !$still && $bed->popSeconds > 0.0 && $stage->value > $was->value) {
                    $bed->popping[$i] = $bed->popSeconds;
                    $plants->setLeafScale($i, $bed->popFrom);
                } else {
                    unset($bed->popping[$i]);
                    $plants->setLeafScale($i, 1.0);
                }
            } elseif (isset($bed->popping[$i])) {
                $left = $still ? 0.0 : $bed->popping[$i] - $dt;
                if ($left <= 0.0) {
                    unset($bed->popping[$i]);
                    $plants->setLeafScale($i, 1.0);
                } else {
                    $bed->popping[$i] = $left;
                    $t = 1.0 - $left / $bed->popSeconds;
                    $ease = $t * $t * (3.0 - 2.0 * $t);
                    $plants->setLeafScale($i, $bed->popFrom + (1.0 - $bed->popFrom) * $ease);
                }
            }
        }
    }
}
