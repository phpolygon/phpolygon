<?php

declare(strict_types=1);

namespace PHPolygon\UI\Widget;

use PHPolygon\Math\Rect;
use PHPolygon\Math\Vec2;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Renderer2DInterface;
use PHPolygon\Rendering\TextAlign;
use PHPolygon\UI\CalloutPlacement;
use PHPolygon\UI\UIStyle;

/**
 * A hint box pinned to a place on screen: a few lines, the first one a title, shown
 * next to {@see $anchor} and kept inside {@see $free} ({@see CalloutPlacement}). To
 * pin it to a world position project that point each frame, e.g. with
 * {@see \PHPolygon\Rendering\ScreenProjection::worldToScreen()}, and set the anchor
 * (null while there is nothing to show).
 *
 * The widget is an overlay: give it the whole layer. It takes no pointer input.
 * Lines are not wrapped; a line wider than the box (limited to the free width) is
 * set smaller.
 */
final class Callout extends Widget
{
    /** The place explained, in the widget's screen space; a point is a rect without size. */
    public ?Rect $anchor = null;
    /** @var array<string> title first */
    public array $lines = [];
    /** Area the box stays in; null = the widget's bounds. */
    public ?Rect $free = null;
    /** Show nothing while the anchor's centre lies outside the free area. */
    public bool $hideWhenAnchorOutside = true;

    public float $gapAbove = 12.0;
    public float $gapBelow = 12.0;
    public float $paddingX = 8.0;
    public float $paddingY = 4.0;
    /** Height of a line; 0 = font size * the style's line height. */
    public float $lineAdvance = 0.0;
    public float $radius = 4.0;
    /** 'left' or 'center'. */
    public string $align = 'left';
    /** Null = the style's font size. */
    public ?float $fontSize = null;
    /** Null = the style's background, text colour, the line colour for the title, no outline. */
    public ?Color $background = null;
    public ?Color $textColor = null;
    public ?Color $titleColor = null;
    public ?Color $outlineColor = null;
    public float $outlineWidth = 1.0;
    /** Font names; null = the style's font. */
    public ?string $font = null;
    public ?string $titleFont = null;
    /** Font the width of the other lines is measured in; null = {@see $font}. */
    public ?string $measureFont = null;

    public function measure(float $availableWidth, float $availableHeight, UIStyle $style): void
    {
        $this->measuredWidth = $availableWidth;
        $this->measuredHeight = $availableHeight;
    }

    public function layout(UIStyle $style): void {}

    public function hitTest(Vec2 $point): bool
    {
        return false;
    }

    /** Whether there is a box to draw this frame. */
    public function isShown(): bool
    {
        if (!$this->visible || $this->anchor === null || $this->lines === []) {
            return false;
        }

        return !$this->hideWhenAnchorOutside || ($this->free ?? $this->bounds)->contains($this->anchor->center());
    }

    public function draw(Renderer2DInterface $renderer, UIStyle $style): void
    {
        $anchor = $this->anchor;
        if ($anchor === null || !$this->isShown()) {
            return;
        }
        $style = $this->resolveStyle($style);
        $free = $this->free ?? $this->bounds;
        $size = $this->fontSize ?? $style->fontSize;
        $advance = $this->lineAdvance > 0.0 ? $this->lineAdvance : $size * $style->lineHeight;
        $font = $this->font ?? $style->fontName;
        $titleFont = $this->titleFont ?? $style->fontName;
        $lines = array_values($this->lines);
        $tall = self::tallLine(implode("\n", $lines), $size, $font, $renderer);
        $advance = max($advance, $tall->pitch ?? 0.0);

        $widest = 0.0;
        foreach ($lines as $i => $line) {
            $renderer->setFont($i === 0 ? $titleFont : ($this->measureFont ?? $font));
            $widest = max($widest, $renderer->measureText($line, $size)->width);
        }
        $width = min($widest + 2 * $this->paddingX, $free->width);
        $height = count($lines) * $advance + 2 * $this->paddingY;
        $box = CalloutPlacement::place($anchor, $width, $height, $free, $this->gapAbove, $this->gapBelow);

        $renderer->drawRoundedRect($box->x, $box->y, $width, $height, $this->radius, $this->background ?? $style->backgroundColor);
        if ($this->outlineColor !== null) {
            $renderer->drawRoundedRectOutline($box->x, $box->y, $width, $height, $this->radius, $this->outlineColor, $this->outlineWidth);
        }

        $centred = $this->align === 'center';
        $x = $centred ? $box->x + $width / 2 : $box->x + $this->paddingX;
        $color = $this->textColor ?? $style->textColor;
        $room = $width - 2 * $this->paddingX;
        foreach ($lines as $i => $line) {
            $renderer->setFont($i === 0 ? $titleFont : $font);
            $renderer->setTextAlign(($centred ? TextAlign::CENTER : TextAlign::LEFT) | TextAlign::MIDDLE);
            $measured = $renderer->measureText($line, $size)->width;
            // Rounded down to a tenth, so the shrunk line surely fits.
            $fitted = $measured <= $room + 1e-6 || $room <= 0.0 ? $size : floor($size * $room / $measured * 10) / 10;
            $renderer->drawText(
                $line,
                $x,
                $box->y + $this->paddingY + ($i + 0.5) * $advance + ($tall?->middleOffset() ?? 0.0),
                $fitted,
                $i === 0 ? ($this->titleColor ?? $color) : $color,
            );
        }
        $renderer->setFont($style->fontName);
    }
}
