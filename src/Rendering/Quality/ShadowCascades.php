<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Quality;

/**
 * Layout of the sun's shadow cascades (VioRenderer3D), kept apart from
 * {@see \PHPolygon\Rendering\GraphicsSettings} so a game can tune it without
 * touching the quality tiers. The defaults are exactly what the renderer did
 * before this object existed: three cascades of half extents 15 / 50 / 150 m at
 * the resolution of the shadow tier, every caster drawn into every cascade it
 * can reach.
 *
 * Everything here is a plain value; nothing names a game. A game passes its own
 * numbers (a city street wants other extents than a flight sim).
 */
final class ShadowCascades
{
    /** Cascades the mesh and froxel shaders can sample (three depth maps on fixed units). */
    public const int MAX_CASCADES = 3;

    /** Smallest and largest per-cascade resolution accepted. */
    public const int MIN_RESOLUTION = 256;
    public const int MAX_RESOLUTION = 8192;

    /** @var list<float> */
    public const array DEFAULT_HALF_EXTENTS = [15.0, 50.0, 150.0];

    /**
     * Half extent (metres) of every cascade's light box, ascending. Normalised:
     * non-positive values are dropped, the rest sorted, at most MAX_CASCADES kept
     * (the smallest ones); an empty result falls back to the defaults.
     *
     * @var list<float>
     */
    public readonly array $halfExtents;

    /**
     * Resolution per cascade in texels; a missing or 0 entry keeps the resolution of
     * the shadow tier. A cascade with its own resolution also snaps its centre to
     * ITS texel grid - without an override the snap keeps the historic 2048 grid.
     *
     * @var list<int>
     */
    public readonly array $resolutions;

    /**
     * Smallest size, in texels of that cascade, one instance of an instanced batch must cover to
     * be drawn into the cascade; 0 or a missing entry = no test. A unit-sized prop is 100+ texels
     * in a 15 m cascade and a handful in a 150 m one: with a limit the far cascades skip what
     * they could not resolve anyway. Default empty = every batch goes everywhere it reaches.
     *
     * @var list<float>
     */
    public readonly array $minCasterTexels;

    /**
     * Largest distance (metres from the shadow camera) up to which a caster of a class
     * casts into the sun cascades: class id => metres, see DrawMesh::$shadowClass. A class
     * without an entry is unlimited. Default empty.
     *
     * @var array<int, float>
     */
    public readonly array $classMaxDistance;

    /**
     * Largest angle (degrees) the sun may turn away from the direction a cached static shadow
     * map was rendered for before it is rendered again. Until then the sun's shadow lags by
     * at most this much. {@see $staticCache}
     */
    public readonly float $staticCacheAngle;

    /**
     * Snap cell (metres) of each cascade's centre while the static cache is on; 0 or missing =
     * a quarter of the cascade's half extent. The cascade follows the camera in steps of this
     * size, so it covers up to half a cell less around the camera than an uncached one.
     *
     * @var list<float>
     */
    public readonly array $staticCacheCell;

    /**
     * @param list<float|int> $halfExtents
     * @param list<int> $resolutions
     * @param bool $honourShadowDistance true: GraphicsSettings::$shadowDistance caps the cascades - the
     *        first cascade that reaches it is shrunk to the distance and the larger ones are dropped.
     *        False (default) ignores it, because every saved settings file holds the old default
     *        of 50 m and honouring it would shrink the cascades of games that never set it.
     * @param bool $perCascadeCulling true (default): an instanced batch is tested against each cascade's
     *        own light volume and only drawn into the ones it reaches. The image does not change, the
     *        draw count does. False = one test against the largest cascade, every batch into every cascade.
     * @param list<float|int> $minCasterTexels see {@see $minCasterTexels}
     * @param array<int, float|int> $classMaxDistance see {@see $classMaxDistance}
     * @param bool $vatCasters true: materials with a vertex animation texture (Material::$vatTexture, baked
     *        crowds) cast the shadow of the pose they are drawn in, through a shadow program that plays the
     *        same clip. False (default): an instanced VAT batch casts its rest-pose mesh, a single VAT
     *        DrawMesh casts nothing - what the renderer did before. Needs a backend that can read the VAT.
     * @param bool $staticCache true: casters flagged `shadowStatic` are rendered into a cached depth map
     *        per cascade, which is copied into the cascade each frame while only the other casters are
     *        drawn on top. The cache is rendered again when the static set changes, when the camera
     *        leaves the cascade's snap cell or when the sun turns more than $staticCacheAngle degrees.
     *        Default off (and without effect on a backend that cannot copy depth).
     * @param float $staticCacheAngle see {@see $staticCacheAngle}
     * @param list<float|int> $staticCacheCell see {@see $staticCacheCell}
     * @param int $staticCacheStagger most cascades rendered again in one frame (0 = all that need it); the
     *        others keep their old cache for a frame or more.
     * @param bool $multiview true: all sun cascades are drawn in ONE pass per caster (php-vio multiview:
     *        a layered depth target, one draw lands in every layer, each with its own light matrix) and
     *        copied into the cascade maps - a third of the draw calls, in exchange for every caster being
     *        sent through every cascade (no per-cascade culling on the GPU side). Needs equal resolution
     *        for the cascades and VIO_FEATURE_MULTIVIEW; not combined with $staticCache. Default off.
     */
    public function __construct(
        array $halfExtents = self::DEFAULT_HALF_EXTENTS,
        array $resolutions = [],
        public readonly bool $honourShadowDistance = false,
        public readonly bool $perCascadeCulling = true,
        array $minCasterTexels = [],
        array $classMaxDistance = [],
        public readonly bool $vatCasters = false,
        public readonly bool $staticCache = false,
        float $staticCacheAngle = 1.0,
        array $staticCacheCell = [],
        public readonly int $staticCacheStagger = 0,
        public readonly bool $multiview = false,
    ) {
        $this->staticCacheAngle = max(0.01, min(45.0, $staticCacheAngle));
        $cells = [];
        foreach ($staticCacheCell as $i => $c) {
            if ($i >= self::MAX_CASCADES) {
                break;
            }
            $cells[] = $c > 0.0 && is_finite($c) ? (float) $c : 0.0;
        }
        $this->staticCacheCell = $cells;
        $sizes = [];
        foreach ($halfExtents as $e) {
            $e = (float) $e;
            if ($e > 0.0 && is_finite($e)) {
                $sizes[] = $e;
            }
        }
        sort($sizes);
        $sizes = array_slice(array_values(array_unique($sizes)), 0, self::MAX_CASCADES);
        $this->halfExtents = $sizes === [] ? self::DEFAULT_HALF_EXTENTS : $sizes;

        $res = [];
        foreach ($resolutions as $i => $r) {
            if ($i >= self::MAX_CASCADES) {
                break;
            }
            $res[] = $r > 0 ? max(self::MIN_RESOLUTION, min(self::MAX_RESOLUTION, $r)) : 0;
        }
        $this->resolutions = $res;

        $min = [];
        foreach ($minCasterTexels as $i => $m) {
            if ($i >= self::MAX_CASCADES) {
                break;
            }
            $min[] = $m > 0.0 && is_finite($m) ? (float) $m : 0.0;
        }
        $this->minCasterTexels = $min;

        $classes = [];
        foreach ($classMaxDistance as $class => $metres) {
            if ($metres > 0.0 && is_finite($metres)) {
                $classes[(int) $class] = (float) $metres;
            }
        }
        $this->classMaxDistance = $classes;
    }

    public function isDefault(): bool
    {
        return $this->halfExtents === self::DEFAULT_HALF_EXTENTS
            && $this->resolutions === []
            && !$this->honourShadowDistance
            && $this->perCascadeCulling
            && $this->minCasterTexels === []
            && $this->classMaxDistance === []
            && !$this->vatCasters
            && !$this->staticCache
            && !$this->multiview;
    }

    /**
     * Half extents in effect for a shadow distance: unchanged unless
     * {@see $honourShadowDistance} is on. Then the first cascade that reaches
     * $shadowDistance becomes $shadowDistance and the larger ones go. A distance
     * beyond the last cascade changes nothing (the cascades are not stretched).
     *
     * @return list<float>
     */
    public function extents(float $shadowDistance): array
    {
        if (!$this->honourShadowDistance || $shadowDistance <= 0.0) {
            return $this->halfExtents;
        }
        $out = [];
        foreach ($this->halfExtents as $e) {
            if ($e >= $shadowDistance) {
                $out[] = $shadowDistance;
                break;
            }
            $out[] = $e;
        }

        return $out;
    }

    /** Resolution of cascade $index: its own entry, else the tier's $tierResolution. */
    public function resolutionOf(int $index, int $tierResolution): int
    {
        $r = $this->resolutions[$index] ?? 0;

        return $r > 0 ? $r : $tierResolution;
    }

    /** Minimum projected instance size (texels) for cascade $index; 0 = no test. */
    public function minTexelsOf(int $index): float
    {
        return $this->minCasterTexels[$index] ?? 0.0;
    }

    /**
     * The distance limit that applies to a caster: the stricter of its own
     * ($ownMax, 0 = none) and its class's; 0 = unlimited.
     */
    public function maxDistanceOf(float $ownMax, int $class): float
    {
        $classMax = $class !== 0 ? ($this->classMaxDistance[$class] ?? 0.0) : 0.0;
        if ($ownMax > 0.0 && $classMax > 0.0) {
            return min($ownMax, $classMax);
        }

        return $ownMax > 0.0 ? $ownMax : $classMax;
    }

    /** Snap cell (metres) of cascade $index for a half extent: its own entry, else a quarter of the extent. */
    public function cellOf(int $index, float $halfExtent): float
    {
        $c = $this->staticCacheCell[$index] ?? 0.0;

        return $c > 0.0 ? $c : $halfExtent / 4.0;
    }

    /** Whether cascade $index has a resolution of its own. */
    public function hasOwnResolution(int $index): bool
    {
        return ($this->resolutions[$index] ?? 0) > 0;
    }

    /**
     * @param list<float|int>|null $halfExtents
     * @param list<int>|null $resolutions
     * @param list<float|int>|null $minCasterTexels
     * @param array<int, float|int>|null $classMaxDistance
     * @param list<float|int>|null $staticCacheCell
     */
    public function with(
        ?array $halfExtents = null,
        ?array $resolutions = null,
        ?bool $honourShadowDistance = null,
        ?bool $perCascadeCulling = null,
        ?array $minCasterTexels = null,
        ?array $classMaxDistance = null,
        ?bool $vatCasters = null,
        ?bool $staticCache = null,
        ?float $staticCacheAngle = null,
        ?array $staticCacheCell = null,
        ?int $staticCacheStagger = null,
        ?bool $multiview = null,
    ): self {
        return new self(
            $halfExtents ?? $this->halfExtents,
            $resolutions ?? $this->resolutions,
            $honourShadowDistance ?? $this->honourShadowDistance,
            $perCascadeCulling ?? $this->perCascadeCulling,
            $minCasterTexels ?? $this->minCasterTexels,
            $classMaxDistance ?? $this->classMaxDistance,
            $vatCasters ?? $this->vatCasters,
            $staticCache ?? $this->staticCache,
            $staticCacheAngle ?? $this->staticCacheAngle,
            $staticCacheCell ?? $this->staticCacheCell,
            $staticCacheStagger ?? $this->staticCacheStagger,
            $multiview ?? $this->multiview,
        );
    }

    /** @return array<string, mixed> */
    public function toJson(): array
    {
        return [
            'halfExtents' => $this->halfExtents,
            'resolutions' => $this->resolutions,
            'honourShadowDistance' => $this->honourShadowDistance,
            'perCascadeCulling' => $this->perCascadeCulling,
            'minCasterTexels' => $this->minCasterTexels,
            'classMaxDistance' => $this->classMaxDistance,
            'vatCasters' => $this->vatCasters,
            'staticCache' => $this->staticCache,
            'staticCacheAngle' => $this->staticCacheAngle,
            'staticCacheCell' => $this->staticCacheCell,
            'staticCacheStagger' => $this->staticCacheStagger,
            'multiview' => $this->multiview,
        ];
    }

    public static function fromJson(mixed $data): self
    {
        if (!is_array($data)) {
            return new self();
        }
        $list = static function (mixed $v, bool $int): ?array {
            if (!is_array($v)) {
                return null;
            }
            $out = [];
            foreach ($v as $x) {
                if (is_int($x) || is_float($x) || (is_string($x) && is_numeric($x))) {
                    $out[] = $int ? (int) $x : (float) $x;
                }
            }
            return $out;
        };
        /** @var list<float>|null $extents */
        $extents = $list($data['halfExtents'] ?? null, false);
        /** @var list<int>|null $resolutions */
        $resolutions = $list($data['resolutions'] ?? null, true);
        /** @var list<float>|null $minTexels */
        $minTexels = $list($data['minCasterTexels'] ?? null, false);
        /** @var list<float>|null $cells */
        $cells = $list($data['staticCacheCell'] ?? null, false);
        $angle = $data['staticCacheAngle'] ?? null;
        $stagger = $data['staticCacheStagger'] ?? null;
        $classes = [];
        if (is_array($data['classMaxDistance'] ?? null)) {
            foreach ($data['classMaxDistance'] as $class => $metres) {
                if (is_numeric($class) && is_numeric($metres)) {
                    $classes[(int) $class] = (float) $metres;
                }
            }
        }

        return new self(
            $extents ?? self::DEFAULT_HALF_EXTENTS,
            $resolutions ?? [],
            ($data['honourShadowDistance'] ?? false) === true,
            ($data['perCascadeCulling'] ?? true) !== false,
            $minTexels ?? [],
            $classes,
            ($data['vatCasters'] ?? false) === true,
            ($data['staticCache'] ?? false) === true,
            is_numeric($angle) ? (float) $angle : 1.0,
            $cells ?? [],
            is_numeric($stagger) ? max(0, (int) $stagger) : 0,
            ($data['multiview'] ?? false) === true,
        );
    }
}
