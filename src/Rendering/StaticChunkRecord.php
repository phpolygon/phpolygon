<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Component\MeshRenderer;
use PHPolygon\Math\Mat4;

/**
 * What a {@see StaticChunk} remembers of one drawable member when its records were built.
 *
 * @internal
 */
final readonly class StaticChunkRecord
{
    /**
     * @param list<float>|null $params
     * @param array{cx: float, cy: float, cz: float, radius: float}|null $sphere
     */
    public function __construct(
        public string $mesh,
        public string $material,
        public Mat4 $matrix,
        public bool $cast,
        public ?array $params,
        public int $layers,
        public bool $hidden,
        public bool $gbuffer,
        public bool $batch,
        public bool $batchTransparent,
        public bool $transparent,
        public ?array $sphere,
        public MeshRenderer $component,
    ) {}
}