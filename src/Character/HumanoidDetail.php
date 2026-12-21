<?php

declare(strict_types=1);

namespace PHPolygon\Character;

/**
 * How finely the kit meshes are built: the one knob set behind a level of detail
 * of a figure. The default is the full kit, byte for byte what the kit has always
 * generated; a coarser level changes only the segment counts around the limbs, head
 * and shoes, the triangle budget of the hand, the shoe laces (gone at half the
 * segments or fewer) and whether the face parts exist. Building a hand takes about
 * the same seconds at any budget: a level saves triangles, not generation time.
 *
 * A level is a kit of its own: {@see HumanoidKit} puts {@see tag()} into the mesh
 * ids, so several levels live in the (global) mesh registry side by side. The
 * engine does not switch between them by distance; the game picks the mesh ids
 * (or the merged figure) per figure.
 */
final readonly class HumanoidDetail
{
    /** The fewest segments around any round part. */
    private const int MIN_SEGMENTS = 6;

    /**
     * @param float $segments scale of every segment count around a limb, the torso, the head and the hair (1 = full)
     * @param ?int $handTriangles triangle budget of one hand's skin; null keeps {@see BodyProfiles::$handTriangles}
     * @param bool $face false leaves eyes, pupils, glints, brows, nose and mouth out of the layout
     */
    public function __construct(
        public float $segments = 1.0,
        public ?int $handTriangles = null,
        public bool $face = true,
    ) {
        if ($segments <= 0.0 || $segments > 1.0) {
            throw new \InvalidArgumentException('HumanoidDetail: segments must be in (0, 1].');
        }
        if ($handTriangles !== null && $handTriangles < 100) {
            throw new \InvalidArgumentException('HumanoidDetail: a hand needs at least 100 triangles.');
        }
    }

    /** The full kit. */
    public static function full(): self
    {
        return new self();
    }

    /** Three quarters of the segments, a light hand: seen from a few metres. */
    public static function medium(): self
    {
        return new self(0.75, 700);
    }

    /** Half the segments, a mitten of a hand, no face parts: seen from far away. */
    public static function low(): self
    {
        return new self(0.5, 200, false);
    }

    public function isFull(): bool
    {
        return $this->segments === 1.0 && $this->handTriangles === null && $this->face;
    }

    /** A segment count at this level: even, never below the minimum, unchanged at full detail. */
    public function segments(int $full): int
    {
        if ($this->segments === 1.0) {
            return $full;
        }

        return max(self::MIN_SEGMENTS, 2 * (int) round($full * $this->segments / 2.0));
    }

    /** Short id part of a level, empty for the full kit. */
    public function tag(): string
    {
        return $this->isFull() ? '' : sprintf('d%d_%d_%d', (int) round($this->segments * 100), $this->handTriangles ?? 0, $this->face ? 1 : 0);
    }
}
