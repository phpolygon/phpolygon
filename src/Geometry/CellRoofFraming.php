<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

/**
 * Timber sizes of the open roof frame {@see CellRoof::framing()} lays out per cell.
 * Lengths are in the roof's units (usually metres).
 */
final readonly class CellRoofFraming
{
    /**
     * @param list<float> $rafters where the rafters sit across a cell, as shares 0..1
     * @param float $rafterSize square cross-section of a rafter
     * @param float $purlinSize cross-section of the purlin at each end of the slope
     * @param float $postSize cross-section of the post under the middle of a purlin
     * @param float $purlinDrop how far under the roof surface the purlins run
     * @param float $purlinInset how far a purlin ends short of the cell sides
     * @param float $minHeight no rafter or purlin end lies lower than this above the roof's base
     * @param float $minPostHeight a post is only set where it would be higher than this
     */
    public function __construct(
        public array $rafters = [0.125, 0.375, 0.625, 0.875],
        public float $rafterSize = 0.1,
        public float $purlinSize = 0.12,
        public float $postSize = 0.1,
        public float $purlinDrop = 0.1,
        public float $purlinInset = 0.05,
        public float $minHeight = 0.05,
        public float $minPostHeight = 0.25,
    ) {}
}
