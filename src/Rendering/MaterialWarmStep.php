<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/**
 * One finished step of {@see VioRenderer3D::warmMaterialPrograms()}: a program that was
 * compiled (or found compiled already, or given up on) for the registered materials.
 * $done runs 1..$total, the total fixed before the first compile.
 */
final readonly class MaterialWarmStep
{
    public function __construct(
        public int $done,
        public int $total,
        /** Program id: `default`, `default_mrt@ns_hologram+cutout`, `default#pz`, `default#tess`, ... */
        public string $program,
        /** Wall time of this step in milliseconds. */
        public float $ms,
    ) {}

    /** "Compiling materials 3 / 9 (33 %)". */
    public function label(string $text = 'Compiling materials'): string
    {
        return ShaderWarmProgress::label($text, $this->done, $this->total);
    }

    /** Where a bar that runs from $from to $to stands after this step. */
    public function fraction(float $from = 0.0, float $to = 1.0): float
    {
        return ShaderWarmProgress::fraction($this->done, $this->total, $from, $to);
    }
}
