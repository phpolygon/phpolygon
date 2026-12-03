<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/**
 * The line box the fonts of one text need at one size, and what places a drawText()
 * inside it. All values in the renderer's units.
 */
final readonly class TextLineMetrics
{
    /**
     * A line box beyond this multiple of the font size is more than the widgets' own
     * estimates leave room for (tall scripts: Arabic, Thai, CJK).
     */
    public const float TALL = 1.3;

    public function __construct(
        public float $size,
        /** Above the baseline: the tallest ascender of the fonts the text uses. */
        public float $ascent,
        /** Below the baseline, positive. */
        public float $descent,
        /** Distance between two baselines. */
        public float $pitch,
        /** How far below y a TextAlign::TOP drawText() puts its baseline. */
        public float $topBaseline,
        /** The height TOP / MIDDLE / BOTTOM alignment works with. */
        public float $alignHeight,
    ) {}

    public function isTall(): bool
    {
        return $this->pitch > $this->size * self::TALL;
    }

    /** Added to y of a TOP-aligned drawText(), the line box starts at y. */
    public function topOffset(): float
    {
        return $this->ascent - $this->topBaseline;
    }

    /** Added to y of a MIDDLE-aligned drawText(), the line box is centred on y. */
    public function middleOffset(): float
    {
        return ($this->ascent - $this->descent) / 2.0 - ($this->topBaseline - $this->alignHeight / 2.0);
    }

    /** Added to y of a BOTTOM-aligned drawText() (negative), the line box ends at y. */
    public function bottomOffset(): float
    {
        return $this->alignHeight - $this->topBaseline - $this->descent;
    }
}
