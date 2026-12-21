<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

use PHPolygon\Math\Rect;
use PHPolygon\Rendering\Renderer2DInterface;
use PHPolygon\Rendering\TextWrap;

/**
 * Geometry of the strips around the panel: header actions (top right), the footer (key legend left, footer actions
 * and info text right, bottom) of one screen. Everything wraps instead of being cut, so a longer language grows the
 * footer upwards rather than overlapping: legend entries flow onto more lines, the right-hand group (actions, info)
 * moves to a line of its own when it does not fit beside the legend, and a long text wraps within the usable width.
 */
final class MenuBarsLayout
{
    /** Pad between a key cap's text and its outline. */
    private const CAP_PAD = 8.0;

    /**
     * @param list<array{key: string, cap: Rect, lines: list<string>, x: float, y: float}> $legend key cap, wrapped action text and where it starts (top-left of the first line)
     * @param list<string> $infoLines
     * @param list<Rect> $header one rect per header item, in item order
     * @param list<Rect> $footerActions one rect per footer item, in item order
     * @param array<string, list<array{rect: Rect, text: string, value: string}>> $segments choice options of a header / footer item, keyed "header:0", "footer:1"
     * @param float|null $footerTop top edge of the footer (strip padding excluded); null when there is nothing in it
     */
    public function __construct(
        public readonly array $legend,
        public readonly float $lineHeight,
        public readonly array $infoLines,
        public readonly float $infoRight,
        public readonly float $infoY,
        public readonly ?Rect $strip,
        public readonly array $header,
        public readonly array $footerActions,
        public readonly array $segments,
        public readonly ?float $footerTop = null,
    ) {}

    public static function compute(
        Renderer2DInterface $renderer,
        Menu $menu,
        MenuStyle $style,
        ?MenuInputDevice $device,
        Rect $usable,
        Rect $screen,
    ): self {
        if ($style->fontId !== '') {
            $renderer->setFont($style->fontId);
        }
        $size = $style->footerSize;
        $measure = static fn(string $text): float => $renderer->measureText($text, $size)->width;
        $lineH = round($size * 1.4);
        $barH = max(MenuStyle::MIN_HIT_SIZE, round($size * 1.6) + 16.0);
        $gap = $style->barGap;
        $left = $usable->x + $style->margin;
        $availW = max(1.0, $usable->width - 2.0 * $style->margin);
        $segments = [];

        // Header: right aligned at the top, wrapping to further lines downwards.
        $header = [];
        $headerItems = $menu->headerItems();
        if ($headerItems !== []) {
            $sizes = [];
            $options = [];
            foreach ($headerItems as $i => $item) {
                [$sizes[$i], $options[$i]] = self::itemWidth($menu, $item, $size, $measure);
            }
            // The first item ends up leftmost: flow from the last one.
            $flowed = self::flowRight(array_reverse($sizes, true), $left + $availW, $usable->y + $style->barMargin, $availW, $barH, $gap);
            foreach ($headerItems as $i => $_) {
                $header[] = $flowed[$i];
                $segments["header:$i"] = self::place($options[$i], $flowed[$i]);
            }
        }

        // Footer: legend entries flow left to right.
        $infoRight = 0.0;
        $footer = $menu->footer;
        $legendWidths = [];
        $lineW = 0.0;
        $lineIndex = 0;
        $entryRows = [];
        if ($footer !== null) {
            foreach ($footer->legendFor($device) as $entry) {
                $key = $menu->text($entry->key);
                $cap = $measure($key) + 2.0 * self::CAP_PAD;
                $lines = TextWrap::linesWithin($menu->text($entry->action), max(20.0, $availW - $cap - 8.0), $measure);
                $textW = 0.0;
                foreach ($lines as $line) {
                    $textW = max($textW, $measure($line));
                }
                $w = $cap + 8.0 + $textW;
                $h = max(round($size * 1.5) + 4.0, count($lines) * $lineH);
                if ($lineW > 0.0 && $lineW + $gap + $w > $availW) {
                    $lineIndex++;
                    $lineW = 0.0;
                }
                $lineW += ($lineW > 0.0 ? $gap : 0.0) + $w;
                $legendWidths[$lineIndex] = $lineW;
                $entryRows[$lineIndex][] = ['key' => $key, 'capW' => $cap, 'lines' => $lines, 'w' => $w, 'h' => $h];
            }
        }
        $lastLegendW = $legendWidths === [] ? 0.0 : $legendWidths[array_key_last($legendWidths)];

        // Right group: footer actions then the info text.
        $actions = $menu->footerItems();
        $actionWidths = [];
        $segmentSizes = [];
        foreach ($actions as $i => $item) {
            [$actionWidths[$i], $segmentSizes[$i]] = self::itemWidth($menu, $item, $size, $measure);
        }
        $info = $footer !== null ? $menu->text($footer->info) : '';
        $infoLines = $info === '' ? [] : TextWrap::linesWithin($info, $availW, $measure);
        $infoW = 0.0;
        foreach ($infoLines as $line) {
            $infoW = max($infoW, $measure($line));
        }
        $infoH = count($infoLines) * $lineH;
        $groupW = array_sum($actionWidths) + $gap * max(0, count($actions) - 1)
            + ($infoLines !== [] ? ($actions !== [] ? $gap : 0.0) + $infoW : 0.0);

        // Vertical stack of footer lines, top to bottom; their heights are known before the bottom edge is.
        $rows = [];
        foreach ($entryRows as $entries) {
            $h = 0.0;
            foreach ($entries as $e) {
                $h = max($h, $e['h']);
            }
            $rows[] = ['kind' => 'legend', 'entries' => $entries, 'h' => $h];
        }
        $groupOnLegendLine = $groupW > 0.0 && $rows !== [] && $lastLegendW + 2.0 * $gap + $groupW <= $availW;
        if ($groupW > 0.0 && $groupOnLegendLine) {
            $last = array_key_last($rows);
            $rows[$last]['h'] = max($rows[$last]['h'], $actions !== [] ? $barH : $infoH);
            $rows[$last]['group'] = true;
        } elseif ($groupW > 0.0) {
            $rows[] = ['kind' => 'group', 'h' => max($actions !== [] ? $barH : 0.0, $infoH), 'group' => true];
        }

        $total = 0.0;
        foreach ($rows as $row) {
            $total += $row['h'];
        }
        $total += max(0, count($rows) - 1) * 4.0;
        $top = $usable->bottom() - $style->barMargin - $total;

        $legend = [];
        $footerRects = [];
        $infoY = 0.0;
        $y = $top;
        foreach ($rows as $row) {
            $h = $row['h'];
            if (isset($row['entries'])) {
                $x = $left;
                foreach ($row['entries'] as $e) {
                    $capH = round($size * 1.5) + 4.0;
                    $capRect = new Rect($x, $y + ($h - $capH) / 2.0, $e['capW'], $capH);
                    $textTop = $y + ($h - count($e['lines']) * $lineH) / 2.0;
                    $legend[] = ['key' => $e['key'], 'cap' => $capRect, 'lines' => $e['lines'], 'x' => $x + $e['capW'] + 8.0, 'y' => $textTop];
                    $x += $e['w'] + $gap;
                }
            }
            if (isset($row['group'])) {
                // Right-aligned: info text at the right edge, the actions to its left.
                $right = $left + $availW;
                if ($infoLines !== []) {
                    $infoY = $y + ($h - $infoH) / 2.0;
                    $infoRight = $right;
                    $right -= $infoW + ($actions !== [] ? $gap : 0.0);
                }
                for ($i = count($actions) - 1; $i >= 0; $i--) {
                    $w = $actionWidths[$i];
                    $footerRects[$i] = new Rect($right - $w, $y + ($h - $barH) / 2.0, $w, $barH);
                    $right -= $w + $gap;
                }
            }
            $y += $h + 4.0;
        }
        ksort($footerRects);
        foreach ($actions as $i => $_) {
            $segments["footer:$i"] = self::place($segmentSizes[$i], $footerRects[$i]);
        }

        $strip = null;
        if ($style->footerBackColor !== null && $rows !== []) {
            // The backing reaches the screen edges (the content stays inside the safe insets).
            $strip = new Rect($screen->x, $top - 12.0, $screen->width, $screen->bottom() - ($top - 12.0));
        }

        return new self(
            $legend,
            $lineH,
            $infoLines,
            $infoRight,
            $infoY,
            $strip,
            $header,
            array_values($footerRects),
            $segments,
            $rows === [] ? null : $top,
        );
    }

    /**
     * The header / footer action under the pointer: its zone and index in {@see Menu::itemsOf()}, or null.
     *
     * @return array{MenuZone, int}|null
     */
    public function actionAt(float $x, float $y): ?array
    {
        foreach ([[MenuZone::Header, $this->header], [MenuZone::Footer, $this->footerActions]] as [$zone, $rects]) {
            foreach ($rects as $index => $rect) {
                if ($x >= $rect->x && $x < $rect->right() && $y >= $rect->y && $y < $rect->bottom()) {
                    return [$zone, $index];
                }
            }
        }

        return null;
    }

    /** The option of a header / footer choice under the pointer, or null (not a choice, or between segments). */
    public function optionAt(MenuZone $zone, int $index, float $x, float $y): ?string
    {
        foreach ($this->segments[$zone->value . ':' . $index] ?? [] as $segment) {
            $r = $segment['rect'];
            if ($x >= $r->x && $x < $r->right() && $y >= $r->y && $y < $r->bottom()) {
                return $segment['value'];
            }
        }

        return null;
    }

    /**
     * Width of an action and, for a choice, the segment of each option (relative widths).
     *
     * @param callable(string): float $measure
     * @return array{float, list<array{text: string, value: string, w: float}>}
     */
    private static function itemWidth(Menu $menu, MenuItem $item, float $size, callable $measure): array
    {
        $segments = [];
        if ($item->type === MenuItem::CHOICE) {
            $total = 0.0;
            foreach ($item->options as $option) {
                $text = $menu->text($item->optionLabels[$option] ?? $option);
                $w = $measure($text) + 20.0;
                $segments[] = ['text' => $text, 'value' => $option, 'w' => $w];
                $total += $w;
            }

            return [max(MenuStyle::MIN_HIT_SIZE, $total), $segments];
        }
        $text = $menu->labelOf($item);
        if ($item->type === MenuItem::TOGGLE) {
            $text .= ': ' . $menu->valueTextOf($item);
        }

        return [max(MenuStyle::MIN_HIT_SIZE, $measure($text) + 28.0), []];
    }

    /**
     * Turn the relative option widths of a choice into rects inside the action's rect.
     *
     * @param list<array{text: string, value: string, w: float}> $segments
     * @return list<array{rect: Rect, text: string, value: string}>
     */
    private static function place(array $segments, Rect $rect): array
    {
        $placed = [];
        $x = $rect->x;
        $sum = 0.0;
        foreach ($segments as $s) {
            $sum += $s['w'];
        }
        // The action is at least 44 wide; spread any extra width over the segments.
        $extra = $segments === [] ? 0.0 : max(0.0, $rect->width - $sum) / count($segments);
        foreach ($segments as $s) {
            $w = $s['w'] + $extra;
            $placed[] = ['rect' => new Rect($x, $rect->y, $w, $rect->height), 'text' => $s['text'], 'value' => $s['value']];
            $x += $w;
        }

        return $placed;
    }

    /**
     * Flow rects of the given widths from $right to the left, starting a new line below when one does not fit.
     *
     * @param array<int, float> $widths
     * @return array<int, Rect> in the order of $widths
     */
    private static function flowRight(array $widths, float $right, float $top, float $availW, float $h, float $gap): array
    {
        $rects = [];
        $x = $right;
        $y = $top;
        $used = 0.0;
        foreach ($widths as $i => $w) {
            if ($used > 0.0 && $used + $gap + $w > $availW) {
                $y += $h + 4.0;
                $x = $right;
                $used = 0.0;
            }
            $x -= $w;
            $rects[$i] = new Rect($x, $y, $w, $h);
            $x -= $gap;
            $used += $w + $gap;
        }

        return $rects;
    }
}
