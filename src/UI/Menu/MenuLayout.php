<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

use PHPolygon\Math\Rect;
use PHPolygon\Rendering\Renderer2DInterface;

/**
 * Where a menu's panel, heading, body text and rows sit on screen. Computed
 * from the renderer's size, so drawing and mouse picking share one geometry.
 */
final class MenuLayout
{
    /**
     * @param list<Rect> $rows one rect per menu item, in item order
     * @param array<int, Rect> $secondary row index => its second button, at the right end inside the row
     */
    private function __construct(
        public readonly Menu $menu,
        public readonly Rect $panel,
        public readonly float $titleY,
        public readonly float $bodyY,
        public readonly float $bodyWidth,
        public readonly array $rows,
        public readonly array $secondary,
    ) {}

    public static function compute(Renderer2DInterface $renderer, Menu $menu, MenuStyle $style): self
    {
        $screenW = (float) $renderer->getWidth();
        $screenH = (float) $renderer->getHeight();
        $placement = $menu->placement ?? $style->placement;

        $width = min($style->panelWidth, max(1.0, $screenW - 2.0 * $style->margin));
        $innerW = $width - 2.0 * $style->padding;
        $rowH = $style->effectiveItemHeight();

        $cursor = $style->padding;
        $titleY = $cursor;
        if ($menu->title !== '') {
            $cursor += round($style->titleSize * 1.3) + $style->itemGap * 2.0;
        }
        $bodyY = $cursor;
        if ($menu->body !== '') {
            if ($style->fontId !== '') {
                $renderer->setFont($style->fontId);
            }
            $cursor += $renderer->measureTextBox($menu->text($menu->body), $innerW, $style->bodySize)->height + $style->itemGap * 3.0;
        }
        $rowsTop = $cursor;
        $count = count($menu->items());
        $height = $rowsTop + $count * $rowH + max(0, $count - 1) * $style->itemGap + $style->padding;

        $x = $placement === MenuPlacement::Left ? $style->margin : round(($screenW - $width) / 2.0);
        $y = max(0.0, round(($screenH - $height) / 2.0));

        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = new Rect($x + $style->padding, $y + $rowsTop + $i * ($rowH + $style->itemGap), $innerW, $rowH);
        }

        $secondary = [];
        foreach ($menu->items() as $i => $item) {
            if (!$item->hasSecondary()) {
                continue;
            }
            if ($style->fontId !== '') {
                $renderer->setFont($style->fontId);
            }
            $text = $renderer->measureText($menu->text((string) $item->secondaryLabel), $style->bodySize)->width;
            // At least a square of the row height (so never below the minimum hit size), at most half the row.
            $w = min(max($rowH, ceil($text) + 24.0), max($rowH, $innerW / 2.0));
            $secondary[$i] = new Rect($rows[$i]->right() - $w, $rows[$i]->y, $w, $rows[$i]->height);
        }

        return new self($menu, new Rect($x, $y, $width, $height), $y + $titleY, $y + $bodyY, $innerW, $rows, $secondary);
    }

    /** Index of the row whose second button is under the pointer, or null. */
    public function secondaryAt(float $x, float $y): ?int
    {
        foreach ($this->secondary as $index => $rect) {
            if ($x >= $rect->x && $x < $rect->right() && $y >= $rect->y && $y < $rect->bottom()) {
                return $index;
            }
        }

        return null;
    }

    /** Index of the row under the pointer, or null. The gap between rows belongs to neither. */
    public function rowAt(float $x, float $y): ?int
    {
        foreach ($this->rows as $index => $rect) {
            if ($x >= $rect->x && $x < $rect->right() && $y >= $rect->y && $y < $rect->bottom()) {
                return $index;
            }
        }

        return null;
    }
}
