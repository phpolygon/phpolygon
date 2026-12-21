<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

use PHPolygon\Math\Rect;
use PHPolygon\Rendering\Renderer2DInterface;
use PHPolygon\Rendering\TextWrap;

/**
 * Where a menu's panel, heading, body text and rows sit on screen. Computed
 * from the renderer's size, so drawing and mouse picking share one geometry.
 */
final class MenuLayout
{
    /** Gap between a row's plaque, value text and second button. */
    private const PART_GAP = 8.0;

    /** Room kept between a panel that was moved out of the footer's way and the footer (its backing strip reaches 12 px above it). */
    private const FOOTER_CLEARANCE = 16.0;

    /**
     * @param list<Rect> $rows one rect per menu item, in item order (taller than the minimum for a row with a second line)
     * @param array<int, Rect> $secondary row index => its second button, at the right end inside the row
     * @param array<int, MenuRowDetail> $details row index => wrapped label and hint, only for rows that use a hint, reason or plaque
     * @param array<int, Rect> $badges row index => its plaque
     */
    private function __construct(
        public readonly Menu $menu,
        public readonly Rect $panel,
        public readonly float $titleY,
        public readonly float $bodyY,
        public readonly float $bodyWidth,
        public readonly array $rows,
        public readonly array $secondary,
        public readonly array $details = [],
        public readonly array $badges = [],
        public readonly ?MenuBarsLayout $bars = null,
    ) {}

    /** @param ?MenuInputDevice $device picks the footer legend (keyboard or pad); null = keyboard */
    public static function compute(Renderer2DInterface $renderer, Menu $menu, MenuStyle $style, ?MenuInputDevice $device = null): self
    {
        $screenW = (float) $renderer->getWidth();
        $screenH = (float) $renderer->getHeight();
        $placement = $menu->placement ?? $style->placement;
        $insets = $style->safeInsets;
        $usable = new Rect($insets->left, $insets->top, $screenW - $insets->left - $insets->right, $screenH - $insets->top - $insets->bottom);

        $width = min($style->panelWidth, max(1.0, $usable->width - 2.0 * $style->margin));
        $innerW = $width - 2.0 * $style->padding;
        $rowH = $style->effectiveItemHeight();
        $inset = $style->padding * 0.5;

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

        // Second buttons first: their width takes room from the label and the value of their row.
        $buttonWidths = [];
        foreach ($menu->items() as $i => $item) {
            if (!$item->hasSecondary()) {
                continue;
            }
            if ($style->fontId !== '') {
                $renderer->setFont($style->fontId);
            }
            $text = $renderer->measureText($menu->text((string) $item->secondaryLabel), $style->bodySize)->width;
            // At least a square of the row height (so never below the minimum hit size), at most half the row.
            $buttonWidths[$i] = min(max($rowH, ceil($text) + 24.0), max($rowH, $innerW / 2.0));
        }

        // Row heights: the minimum, or more for a row whose label and second line wrap onto several lines.
        $details = [];
        $badgeSizes = [];
        $heights = [];
        foreach ($menu->items() as $i => $item) {
            $heights[$i] = $rowH;
            if (!$item->hasExtras()) {
                continue;
            }
            if ($style->fontId !== '') {
                $renderer->setFont($style->fontId);
            }
            $badge = $menu->badgeOf($item);
            $reserved = ($buttonWidths[$i] ?? 0.0) > 0.0 ? $buttonWidths[$i] + self::PART_GAP : 0.0;
            if ($badge !== '') {
                $bw = $renderer->measureText($badge, $style->effectiveBadgeSize())->width + 20.0;
                $bh = round($style->effectiveBadgeSize() * 1.4) + 6.0;
                $badgeSizes[$i] = [$bw, $bh];
                $reserved += $bw + self::PART_GAP;
            }
            $value = $menu->valueTextOf($item);
            if ($value !== '') {
                $reserved += $renderer->measureText($item->type === MenuItem::CHOICE ? "< $value >" : $value, $style->textSize)->width + self::PART_GAP;
            }
            $room = max(40.0, $innerW - 2.0 * $inset - 12.0 - $reserved);
            $labelLines = TextWrap::linesWithin($menu->labelOf($item), $room, static fn(string $t): float => $renderer->measureText($t, $style->textSize)->width);
            $hint = $menu->hintOf($item);
            $hintSize = $style->effectiveHintSize();
            $hintLines = $hint === '' ? [] : TextWrap::linesWithin($hint, $room, static fn(string $t): float => $renderer->measureText($t, $hintSize)->width);
            $detail = new MenuRowDetail($labelLines === [] ? [''] : $labelLines, $hintLines, round($style->textSize * 1.25), round($hintSize * 1.3));
            $details[$i] = $detail;
            $heights[$i] = max($rowH, $detail->contentHeight() + 2.0 * MenuRowDetail::PAD_Y);
        }

        $height = $rowsTop + array_sum($heights) + max(0, $count - 1) * $style->itemGap + $style->padding;

        $anchor = $menu->anchor ?? $style->anchor;
        if ($anchor !== null) {
            $freeW = $usable->width - 2.0 * $style->margin - $width;
            $freeH = $usable->height - 2.0 * $style->margin - $height;
            $x = $usable->x + $style->margin + $freeW * $anchor->x + $anchor->offsetX;
            $y = $usable->y + $style->margin + $freeH * $anchor->y + $anchor->offsetY;
            // Keep the panel inside the usable screen whenever it fits.
            if ($width <= $usable->width) {
                $x = max($usable->x, min($x, $usable->right() - $width));
            }
            if ($height <= $usable->height) {
                $y = max($usable->y, min($y, $usable->bottom() - $height));
            }
            $x = round($x);
            $y = round($y);
        } else {
            $x = $placement === MenuPlacement::Left ? $usable->x + $style->margin : round($usable->x + ($usable->width - $width) / 2.0);
            $y = max($usable->y, round($usable->y + ($usable->height - $height) / 2.0));
        }

        // Header and footer are drawn on top of the screen, not inside the panel: a panel that would run into the
        // footer is moved up out of its way (as far as the usable screen allows).
        $bars = null;
        if ($menu->hasBars() || $menu->footer !== null) {
            $bars = MenuBarsLayout::compute($renderer, $menu, $style, $device, $usable, new Rect(0.0, 0.0, $screenW, $screenH));
            if ($bars->footerTop !== null && $y + $height > $bars->footerTop - self::FOOTER_CLEARANCE) {
                $y = max($usable->y, round($bars->footerTop - self::FOOTER_CLEARANCE - $height));
            }
        }

        $rows = [];
        $rowY = $y + $rowsTop;
        for ($i = 0; $i < $count; $i++) {
            $rows[] = new Rect($x + $style->padding, $rowY, $innerW, $heights[$i]);
            $rowY += $heights[$i] + $style->itemGap;
        }

        $secondary = [];
        foreach ($buttonWidths as $i => $w) {
            $secondary[$i] = new Rect($rows[$i]->right() - $w, $rows[$i]->y, $w, $rows[$i]->height);
        }

        $badges = [];
        foreach ($badgeSizes as $i => [$bw, $bh]) {
            $right = isset($secondary[$i]) ? $secondary[$i]->x - self::PART_GAP : $rows[$i]->right() - $inset;
            $badges[$i] = new Rect($right - $bw, $rows[$i]->y + ($rows[$i]->height - $bh) / 2.0, $bw, $bh);
        }

        return new self($menu, new Rect($x, $y, $width, $height), $y + $titleY, $y + $bodyY, $innerW, $rows, $secondary, $details, $badges, $bars);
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

    /** The option of a header / footer choice under the pointer, or null. */
    public function optionAt(MenuZone $zone, int $index, float $x, float $y): ?string
    {
        return $this->bars?->optionAt($zone, $index, $x, $y);
    }

    /**
     * The header / footer action under the pointer: its zone and its index in {@see Menu::itemsOf()}, or null.
     *
     * @return array{MenuZone, int}|null
     */
    public function actionAt(float $x, float $y): ?array
    {
        return $this->bars?->actionAt($x, $y);
    }
}
