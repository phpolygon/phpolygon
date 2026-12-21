<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/**
 * Several looks in ONE material, so one mesh can carry them: a small colour texture (albedo), a linear ORM texture
 * (glTF layout: G = roughness, B = metallic) and, when an entry glows, an emission texture. Each entry owns a square
 * cell; the vertices of a part get the UV of its cell centre (a constant UV per part, see
 * {@see \PHPolygon\Character\HumanoidLayout::merged()}), and the material reads that cell at mip 0, so no filter tap
 * leaves it. No vertex attribute, no renderer change: batching, shadows, instancing and skinned draws see an ordinary
 * textured material.
 *
 * Carried per entry: albedo, roughness, metallic, emission. Everything else of {@see Material} is per draw (see
 * {@see canCarry()}). The material keeps `roughness = 1` and `metallic = 0` unless an entry is metallic, so a program
 * that leaves the ORM map out (logged once, see CLAUDE.md "Material maps") draws the figure matte, not as a mirror.
 *
 * A pure function of its entries: the same entries give the same bytes in any thread.
 */
final readonly class SurfacePalette
{
    /** Texels per cell side: a cell is read at mip 0 at its centre, so every bilinear tap stays inside it. */
    public const int CELL = 4;

    private const int MAX_WIDTH = 4096;

    /** The mip bias that forces mip 0 (the shader scales the UV derivatives by 2^bias). */
    private const float MIP_ZERO = -16.0;

    /** @var list<string> */
    private array $keys;
    private int $columns;
    private int $rows;

    /** @param array<string, PaletteEntry> $entries look per key (a material id, a role: the caller's choice) */
    private function __construct(private array $entries)
    {
        if ($entries === []) {
            throw new \InvalidArgumentException('SurfacePalette: a palette needs at least one entry.');
        }
        $this->keys = array_map('strval', array_keys($entries));
        $perRow = intdiv(self::MAX_WIDTH, self::CELL);
        $this->columns = min(count($entries), $perRow);
        $this->rows = intdiv(count($entries) + $this->columns - 1, $this->columns);
    }

    /** @param array<string, PaletteEntry> $entries */
    public static function of(array $entries): self
    {
        return new self($entries);
    }

    /**
     * The palette of registered materials, keyed by material id, in the given order.
     *
     * @param list<string> $materialIds
     * @throws \InvalidArgumentException for an id that is not registered or whose material the palette cannot carry
     */
    public static function fromMaterials(array $materialIds): self
    {
        $entries = [];
        foreach ($materialIds as $id) {
            $material = MaterialRegistry::get($id)
                ?? throw new \InvalidArgumentException("SurfacePalette: material '{$id}' is not registered.");
            if (!self::canCarry($material)) {
                throw new \InvalidArgumentException("SurfacePalette: material '{$id}' cannot share a draw (transparent, textured or shaded by a mode of its own).");
            }
            $entries[$id] = PaletteEntry::fromMaterial($material);
        }

        return new self($entries);
    }

    /**
     * Whether a material is fully described by albedo, roughness, metallic and emission: opaque, no cut-out, no
     * texture of its own, the default shader. Anything else (SSS, clearcoat, sheen, refraction, patterns) is a
     * per-draw setting the shared material cannot give one part and not another.
     */
    public static function canCarry(Material $material): bool
    {
        return $material->alpha >= 1.0
            && $material->alphaCutoff <= 0.0
            && $material->shader === 'default'
            && $material->albedoTexture === null
            && $material->normalTexture === null
            && $material->ormTexture === null
            && $material->emissionTexture === null;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return $this->keys;
    }

    public function has(string $key): bool
    {
        return isset($this->entries[$key]);
    }

    public function count(): int
    {
        return count($this->keys);
    }

    public function width(): int
    {
        return $this->columns * self::CELL;
    }

    public function height(): int
    {
        return $this->rows * self::CELL;
    }

    /**
     * The UV of an entry's cell centre.
     *
     * @return array{0: float, 1: float}
     * @throws \OutOfBoundsException
     */
    public function uv(string $key): array
    {
        $i = array_search($key, $this->keys, true);
        if ($i === false) {
            throw new \OutOfBoundsException("SurfacePalette: no entry '{$key}'.");
        }

        return [(($i % $this->columns) + 0.5) / $this->columns, (intdiv($i, $this->columns) + 0.5) / $this->rows];
    }

    public function hasEmission(): bool
    {
        return $this->emissionScale() > 0.0;
    }

    public function hasMetallic(): bool
    {
        foreach ($this->entries as $e) {
            if ($e->metallic > 0.0) {
                return true;
            }
        }

        return false;
    }

    /** The largest emission component of any entry (the factor the emission texture is normalised by); 0 = none glows. */
    public function emissionScale(): float
    {
        $max = 0.0;
        foreach ($this->entries as $e) {
            if ($e->emission !== null) {
                $max = max($max, $e->emission->r, $e->emission->g, $e->emission->b);
            }
        }

        return $max;
    }

    /** RGBA8 albedo texture, top row first; `$srgb` encodes the colours for an sRGB upload. */
    public function albedoRgba(bool $srgb = true): string
    {
        return $this->paint(function (PaletteEntry $e) use ($srgb): array {
            $c = $srgb ? $e->albedo->toSrgb() : $e->albedo;

            return [$c->r, $c->g, $c->b, 1.0];
        }, [0.0, 0.0, 0.0, 1.0]);
    }

    /** RGBA8 ORM texture (linear): R occlusion 1, G roughness, B metallic. */
    public function ormRgba(): string
    {
        return $this->paint(static fn (PaletteEntry $e): array => [1.0, $e->roughness, $e->metallic, 1.0], [1.0, 1.0, 0.0, 1.0]);
    }

    /** RGBA8 emission texture (linear colour divided by {@see emissionScale()}); null when nothing glows. */
    public function emissionRgba(): ?string
    {
        $scale = $this->emissionScale();
        if ($scale <= 0.0) {
            return null;
        }

        return $this->paint(static function (PaletteEntry $e) use ($scale): array {
            $c = $e->emission;

            return $c === null ? [0.0, 0.0, 0.0, 1.0] : [$c->r / $scale, $c->g / $scale, $c->b / $scale, 1.0];
        }, [0.0, 0.0, 0.0, 1.0]);
    }

    /** A hash of every byte the palette produces: the cache key for a texture upload. */
    public function fingerprint(): string
    {
        return hash('xxh128', $this->albedoRgba(false) . $this->ormRgba() . ($this->emissionRgba() ?? '') . $this->emissionScale());
    }

    /**
     * The material that shows this palette; its textures are named `{$textureBase}_albedo`, `_orm` and
     * `_emission` (see {@see install()}). `$srgb` = the albedo texture is uploaded in an sRGB format.
     */
    public function material(string $textureBase, bool $srgb): Material
    {
        $scale = $this->emissionScale();
        $emits = $scale > 0.0;
        $material = new Material(
            albedo: new Color(1.0, 1.0, 1.0),
            roughness: 1.0,
            metallic: $this->hasMetallic() ? 1.0 : 0.0,
            emission: $emits ? new Color($scale, $scale, $scale) : new Color(0.0, 0.0, 0.0),
            albedoTexture: $textureBase . '_albedo',
            mipBias: self::MIP_ZERO,
            albedoSrgb: $srgb,
        );
        $material = $material->withOrmTexture($textureBase . '_orm', 0.0);
        if ($emits) {
            $material = $material->withEmissionTexture($textureBase . '_emission');
        }

        return $material;
    }

    /**
     * Upload the textures and register the material under `$id` (textures `{$id}_albedo`, `_orm`, `_emission`).
     * Register before the renderer warms its shaders, like any material that names a map.
     */
    public function install(TextureManager $textures, string $id): Material
    {
        $srgb = $textures->srgbAvailable();
        $w = $this->width();
        $h = $this->height();
        if ($srgb) {
            $textures->loadRgbaSrgb($id . '_albedo', $w, $h, $this->albedoRgba(true));
        } else {
            $textures->loadRgba($id . '_albedo', $w, $h, $this->albedoRgba(false));
        }
        $textures->loadRgba($id . '_orm', $w, $h, $this->ormRgba());
        $emission = $this->emissionRgba();
        if ($emission !== null) {
            $textures->loadRgba($id . '_emission', $w, $h, $emission);
        }
        $material = $this->material($id, $srgb);
        MaterialRegistry::register($id, $material);

        return $material;
    }

    /**
     * @param \Closure(PaletteEntry): array{0: float, 1: float, 2: float, 3: float} $texel
     * @param array{0: float, 1: float, 2: float, 3: float} $fill texel of unused cells
     */
    private function paint(\Closure $texel, array $fill): string
    {
        $w = $this->width();
        $rowBytes = '';
        $rows = [];
        for ($row = 0; $row < $this->rows; $row++) {
            $cells = '';
            for ($col = 0; $col < $this->columns; $col++) {
                $i = $row * $this->columns + $col;
                $t = $i < count($this->keys) ? $texel($this->entries[$this->keys[$i]]) : $fill;
                $cells .= str_repeat(self::bytes($t), self::CELL);
            }
            $rows[] = str_repeat($cells, self::CELL);
        }
        $rowBytes = implode('', $rows);
        assert(strlen($rowBytes) === $w * $this->height() * 4);

        return $rowBytes;
    }

    /** @param array{0: float, 1: float, 2: float, 3: float} $c */
    private static function bytes(array $c): string
    {
        return chr(self::byte($c[0])) . chr(self::byte($c[1])) . chr(self::byte($c[2])) . chr(self::byte($c[3]));
    }

    /** @return int<0, 255> */
    private static function byte(float $v): int
    {
        return max(0, min(255, (int) round($v * 255.0)));
    }
}
