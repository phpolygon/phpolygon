<?php

declare(strict_types=1);

namespace PHPolygon\UI;

use InvalidArgumentException;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Renderer2DInterface;

/**
 * Draws a subtitle at the bottom of an area: wrapped, centred, on a background, at the player's text size.
 * Text with more lines than `maxLines` is shown page by page over the time of its line, each page for its
 * share of the characters, so a long sentence never covers the picture.
 *
 * All sizes are in the renderer's own units (a scaled renderer keeps working). It uses the font the
 * renderer has set and changes no renderer state. Only the font size follows the text scale; width,
 * margin and padding stay.
 */
final class SubtitleBox
{
    private readonly Color $textColor;

    private readonly Color $background;

    /**
     * @param float $maxWidth      widest the box gets
     * @param float $widthFraction widest the box gets as a share of the area, for narrow screens
     * @param float $bottomMargin  from the bottom of the area to the bottom of the box
     * @param float $lineSpacing   distance between two lines as a multiple of the font size
     */
    public function __construct(
        private readonly float $fontSize = 22.0,
        private readonly float $maxWidth = 900.0,
        private readonly float $widthFraction = 0.8,
        private readonly float $bottomMargin = 48.0,
        private readonly int $maxLines = 2,
        private readonly float $lineSpacing = 1.35,
        private readonly float $padding = 12.0,
        private readonly float $radius = 6.0,
        ?Color $textColor = null,
        ?Color $background = null,
    ) {
        if ($maxLines < 1 || $fontSize <= 0.0 || $maxWidth <= 0.0 || $widthFraction <= 0.0 || $lineSpacing <= 0.0) {
            throw new InvalidArgumentException('SubtitleBox needs at least one line and positive sizes.');
        }
        $this->textColor = $textColor ?? new Color(1.0, 1.0, 1.0, 1.0);
        $this->background = $background ?? new Color(0.0, 0.0, 0.0, 0.65);
    }

    /**
     * The lines of `$text` as they are shown, grouped into pages of at most `maxLines`.
     *
     * @return list<list<string>>
     */
    public function pages(Renderer2DInterface $renderer, string $text, float $areaWidth, ?TextScale $scale = null): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        $size = $scale !== null ? $scale->font($this->fontSize) : $this->fontSize;
        $column = max(1.0, min($this->maxWidth, $areaWidth * $this->widthFraction) - 2.0 * $this->padding);
        $wrapped = WrappedText::fit(
            $text,
            $column,
            static fn (string $line): float => $renderer->measureText($line, $size)->width,
            $size * $this->lineSpacing,
        );
        $lines = array_values(array_filter(explode("\n", $wrapped->text), static fn (string $l): bool => $l !== ''));

        return array_chunk($lines, max(1, $this->maxLines));
    }

    /**
     * Draw at the bottom centre of the area `$x, $y, $width, $height`.
     *
     * @param float $progress how far through its time the line is, 0..1; picks the page
     * @param float $alpha    fades text and background together
     */
    public function draw(
        Renderer2DInterface $renderer,
        string $text,
        float $x,
        float $y,
        float $width,
        float $height,
        float $progress = 0.0,
        ?TextScale $scale = null,
        float $alpha = 1.0,
    ): void {
        $alpha = min(1.0, $alpha);
        $pages = $alpha > 0.0 ? $this->pages($renderer, $text, $width, $scale) : [];
        if ($pages === []) {
            return;
        }
        $lines = $this->pageAt($pages, $progress);
        $size = $scale !== null ? $scale->font($this->fontSize) : $this->fontSize;
        $pitch = $size * $this->lineSpacing;

        $widest = 0.0;
        foreach ($lines as $line) {
            $widest = max($widest, $renderer->measureText($line, $size)->width);
        }
        $boxWidth = $widest + 2.0 * $this->padding;
        $boxHeight = count($lines) * $pitch + 2.0 * $this->padding;
        $centre = $x + $width / 2.0;
        $top = $y + $height - $this->bottomMargin - $boxHeight;

        $background = $this->faded($this->background, $alpha);
        if ($this->radius > 0.0) {
            $renderer->drawRoundedRect($centre - $boxWidth / 2.0, $top, $boxWidth, $boxHeight, $this->radius, $background);
        } else {
            $renderer->drawRect($centre - $boxWidth / 2.0, $top, $boxWidth, $boxHeight, $background);
        }
        $color = $this->faded($this->textColor, $alpha);
        foreach ($lines as $i => $line) {
            $renderer->drawTextCentered($line, $centre, $top + $this->padding + ($i + 0.5) * $pitch, $size, $color);
        }
    }

    /**
     * @param non-empty-list<list<string>> $pages
     * @return list<string>
     */
    private function pageAt(array $pages, float $progress): array
    {
        $lengths = array_map(static fn (array $page): int => mb_strlen(implode(' ', $page)), $pages);
        $at = max(0.0, $progress) * array_sum($lengths);
        $end = 0;
        foreach ($pages as $i => $page) {
            $end += $lengths[$i];
            if ($at < $end) {
                return $page;
            }
        }

        return $pages[count($pages) - 1];
    }

    private function faded(Color $color, float $alpha): Color
    {
        return new Color($color->r, $color->g, $color->b, $color->a * $alpha);
    }
}
