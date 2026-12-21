<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/**
 * How a row with a second line or a plaque is laid out: the label and the hint wrapped to the room that is left of
 * the row's right-hand parts. Only rows that use those options get one ({@see MenuLayout::$details}); a plain row is
 * a single label line and has none.
 */
final class MenuRowDetail
{
    /**
     * @param list<string> $labelLines
     * @param list<string> $hintLines
     */
    public function __construct(
        public readonly array $labelLines,
        public readonly array $hintLines,
        public readonly float $labelLineHeight,
        public readonly float $hintLineHeight,
    ) {}

    /** Height of the text block (label lines, then the hint lines with a small gap between). */
    public function contentHeight(): float
    {
        $height = count($this->labelLines) * $this->labelLineHeight;
        if ($this->hintLines !== []) {
            $height += self::HINT_GAP + count($this->hintLines) * $this->hintLineHeight;
        }

        return $height;
    }

    /** Space between the label block and the hint block. */
    public const HINT_GAP = 2.0;

    /** Space above and below the text block inside the row. */
    public const PAD_Y = 8.0;
}
