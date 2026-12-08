<?php

declare(strict_types=1);

namespace PHPolygon\Testing;

use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/** One camera setup of a {@see FigurePreview}. */
final readonly class FigurePreviewShot
{
    public function __construct(
        /** "<figure>-<view>", usable as a file name. */
        public string $name,
        public Vec3 $eye,
        public Quaternion $rotation,
        public float $fov,
        public float $near,
        /** Through the figure's own eyes (keep the head hidden). */
        public bool $firstPerson = false,
    ) {}
}
