<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\Command\DrawMesh;

/**
 * State of one chunk of {@see StaticChunks}: its members and the draw records derived from them.
 * Internal to the registry (public fields keep the per-frame reads free of calls).
 *
 * @internal
 */
final class StaticChunk
{
    /** @var array<int, int> member entity ids (id => id) */
    public array $members = [];

    /** @var array<int, Mat4> world matrix of each member as the records were built (identity = unmoved) */
    public array $matrixOf = [];

    /** @var list<StaticChunkRecord> one record per drawable member */
    public array $records = [];

    /** @var list<object> camera-pass commands */
    public array $main = [];

    /** @var list<object> shadow-only commands */
    public array $shadow = [];

    /**
     * Batchable members left to the frame's cross-chunk batching (key mesh|material|cast): the
     * component of the first member and the matrices.
     *
     * @var array<string, array{0: \PHPolygon\Component\MeshRenderer, 1: list<Mat4>}>
     */
    public array $batches = [];

    /** @var array<int, list<DrawMesh>> shadowless mirror draws per layer mask */
    public array $mirror = [];

    /** Largest member bounding radius (metres), for the chunk-level screen-size LOD. */
    public float $maxRadius = 0.0;

    public int $builds = 0;

    /** Members that left because their world matrix was replaced. */
    public int $evictions = 0;

    public function __construct(
        public readonly string $key,
        public readonly int $handle,
        public readonly bool $shadowStatic,
        public readonly bool $groupInstancing,
    ) {}
}
