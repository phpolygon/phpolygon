<?php

declare(strict_types=1);

namespace PHPolygon\Geometry\Atlas;

use InvalidArgumentException;

/** Settings of {@see ChartAtlas::build()}. */
final readonly class ChartAtlasOptions
{
    /**
     * @param int $maxSize largest edge of the page in texels
     * @param int $minSize smallest edge of the page in texels
     * @param int $padding texels kept free around every chart: two charts are at least twice as far
     *                     apart, and no chart comes closer than this to the page edge
     * @param AtlasPageShape $shape which page sizes are allowed
     * @param int $alignment edge multiple of {@see AtlasPageShape::Aligned}; 8 leaves a half-size
     *                       map a multiple of 4, as block compression wants it
     * @param ChartRotation $rotation how charts may be turned
     * @param float $joinThreshold how far a face may turn from its chart's axis and still join it:
     *                             the least cosine between face normal and axis
     * @param float $minFill a chart covering less than this share of its rectangle is cut in two;
     *                       0 cuts only charts that are larger than the largest page
     * @param float $crumbSize a chart shorter than this many texels both ways joins a neighbouring
     *                         chart, whichever way it faces: noisy iso-surfaces break up into
     *                         thousands of such facets, each paying for its own padding. Within the
     *                         crumb's few texels the host chart may then overlap itself. 0 keeps
     *                         every chart facing its own axis and free of folds from this.
     */
    public function __construct(
        public int $maxSize = 2048,
        public int $minSize = 16,
        public int $padding = 3,
        public AtlasPageShape $shape = AtlasPageShape::Aligned,
        public int $alignment = 8,
        public ChartRotation $rotation = ChartRotation::Free,
        public float $joinThreshold = 0.45,
        public float $minFill = 0.55,
        public float $crumbSize = 4.0,
    ) {
        if (!is_finite($crumbSize) || $crumbSize < 0.0) {
            throw new InvalidArgumentException("Atlas crumbSize must not be negative, got $crumbSize.");
        }
        if ($minSize < 1 || $maxSize < $minSize) {
            throw new InvalidArgumentException("Atlas page sizes must satisfy 1 <= minSize <= maxSize, got $minSize and $maxSize.");
        }
        if ($padding < 1 || $maxSize <= 2 * $padding + 1) {
            throw new InvalidArgumentException("Atlas padding must be at least 1 and fit the page, got $padding.");
        }
        if ($alignment < 1) {
            throw new InvalidArgumentException("Atlas alignment must be at least 1, got $alignment.");
        }
        if ($shape === AtlasPageShape::Aligned) {
            if ($maxSize % $alignment !== 0) {
                throw new InvalidArgumentException("Atlas maxSize $maxSize is no multiple of the alignment $alignment.");
            }
        } elseif (($maxSize & ($maxSize - 1)) !== 0 || ($minSize & ($minSize - 1)) !== 0) {
            throw new InvalidArgumentException("Power of two atlas pages need power of two limits, got $minSize and $maxSize.");
        }
        if ($joinThreshold < 0.0 || $joinThreshold >= 1.0) {
            throw new InvalidArgumentException("Atlas joinThreshold must be in [0, 1), got $joinThreshold.");
        }
        if ($minFill < 0.0 || $minFill >= 1.0) {
            throw new InvalidArgumentException("Atlas minFill must be in [0, 1), got $minFill.");
        }
    }
}
