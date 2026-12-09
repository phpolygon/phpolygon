<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Shadow;

/**
 * What the shadowed point lights' cubes were signed with, kept across frames. A cube's
 * signature is built from the casters in reach of its light; with the same casters and the
 * same light the tokens are the same, so a frame whose inputs match the last one's does not
 * walk the casters again, it takes the tokens of the light from here.
 *
 * The caller builds a FRAME KEY out of everything the tokens read besides the light itself
 * (a counter of the individual casters' records, the instance bytes and the sway / dapple
 * look of every batch in reach, the mesh and material generations, wind and the switches),
 * and a LIGHT KEY out of the exact bits of a light's position and radius. A key that differs
 * in any part drops everything; a frame that cannot be keyed (a batch whose bytes cannot be
 * compared, a skinned caster) passes null and caches nothing. Pure PHP, no GPU.
 */
final class PointShadowTokenCache
{
    /** Lights kept per frame key; a light that moves every frame must not grow the table without end. */
    public const int MAX_LIGHTS = 64;

    /** @var array<string, mixed>|null */
    private ?array $key = null;

    /** @var array<string, string> light key => tokens */
    private array $tokens = [];

    /**
     * Start a frame. $key null: this frame is not cacheable and nothing is kept.
     *
     * @param array<string, mixed>|null $key
     */
    public function begin(?array $key): void
    {
        if ($key === null) {
            $this->key = null;
            $this->tokens = [];

            return;
        }
        if ($key !== $this->key) {
            $this->key = $key;
            $this->tokens = [];
        }
    }

    public function active(): bool
    {
        return $this->key !== null;
    }

    /** The tokens of the light, or null when this frame's key is new or the light was not seen under it. */
    public function get(string $lightKey): ?string
    {
        return $this->key === null ? null : ($this->tokens[$lightKey] ?? null);
    }

    public function put(string $lightKey, string $tokens): void
    {
        if ($this->key === null) {
            return;
        }
        if (count($this->tokens) >= self::MAX_LIGHTS) {
            $this->tokens = [];
        }
        $this->tokens[$lightKey] = $tokens;
    }

    /** The exact bits of a light's position and radius. */
    public static function lightKey(float $x, float $y, float $z, float $radius): string
    {
        return pack('e4', $x, $y, $z, $radius);
    }

    public function forget(): void
    {
        $this->key = null;
        $this->tokens = [];
    }
}
