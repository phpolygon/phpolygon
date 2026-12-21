<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

use PHPolygon\Math\Rect;
use PHPolygon\Math\Vec2;
use PHPolygon\Rendering\Renderer2DInterface;
use PHPolygon\Rendering\TextAlign;

/**
 * Draws the top screen of a menu on a {@see Renderer2DInterface}. The focused
 * row is a filled bar in {@see MenuStyle::$focusColor} with an accent marker and
 * outline, so focus stays visible without relying on colour alone.
 */
final class MenuRenderer
{
    /**
     * @param MenuBackdrop|null $backdrop drawn first, below the dimming, the panel and the footer
     * @param MenuBackdropClock|null $clock time and reduced-motion flag for the backdrop; without one it gets time 0
     *        and the engine's reduced-motion setting
     * @param MenuInputDevice|null $device which footer legend to show ({@see MenuInput::device()}); null = keyboard
     * @return MenuLayout the geometry that was drawn; hand it to {@see MenuInput::process()} for mouse picking
     */
    public static function draw(
        Renderer2DInterface $renderer,
        Menu $menu,
        MenuStyle $style,
        ?MenuBackdrop $backdrop = null,
        ?MenuBackdropClock $clock = null,
        ?MenuInputDevice $device = null,
    ): MenuLayout {
        $layout = MenuLayout::compute($renderer, $menu, $style, $device);
        $panel = $layout->panel;

        $renderer->saveState();
        try {
            if ($backdrop !== null) {
                $clock ??= new MenuBackdropClock();
                $renderer->saveState();
                try {
                    $backdrop->draw($renderer, $clock->time(), $clock->reducedMotion());
                } finally {
                    $renderer->restoreState();
                }
            }
            if ($menu->dimBackground) {
                $renderer->drawRect(0.0, 0.0, (float) $renderer->getWidth(), (float) $renderer->getHeight(), $style->dimColor);
            }
            $renderer->drawRoundedRect($panel->x, $panel->y, $panel->width, $panel->height, $style->cornerRadius, $style->panelColor);
            $renderer->drawRoundedRectOutline($panel->x, $panel->y, $panel->width, $panel->height, $style->cornerRadius, $style->panelBorderColor, 1.0);

            $innerX = $panel->x + $style->padding;
            if ($menu->title !== '') {
                $renderer->setFont($style->titleFontId !== '' ? $style->titleFontId : $style->fontId);
                $renderer->setTextAlign(TextAlign::LEFT | TextAlign::TOP);
                $renderer->drawText($menu->text($menu->title), $innerX, $layout->titleY, $style->titleSize, $style->titleColor);
            }
            $renderer->setFont($style->fontId);
            if ($menu->body !== '') {
                $renderer->setTextAlign(TextAlign::LEFT | TextAlign::TOP);
                $renderer->drawTextBox($menu->text($menu->body), $innerX, $layout->bodyY, $layout->bodyWidth, $style->bodySize, $style->bodyColor);
            }

            $rowsFocused = $menu->zone() === MenuZone::Rows;
            foreach ($menu->items() as $index => $item) {
                $button = $layout->secondary[$index] ?? null;
                self::drawRow(
                    $renderer,
                    $menu,
                    $style,
                    $item,
                    $layout->rows[$index],
                    $rowsFocused && $index === $menu->selectedIndex(),
                    $button,
                    $layout->details[$index] ?? null,
                    $layout->badges[$index] ?? null,
                );
                if ($button !== null) {
                    self::drawSecondary($renderer, $menu, $style, $item, $button);
                }
            }

            if ($layout->bars !== null) {
                self::drawBars($renderer, $menu, $style, $layout->bars);
            }
        } finally {
            $renderer->restoreState();
        }

        return $layout;
    }

    private static function drawRow(
        Renderer2DInterface $renderer,
        Menu $menu,
        MenuStyle $style,
        MenuItem $item,
        Rect $row,
        bool $focused,
        ?Rect $button,
        ?MenuRowDetail $detail,
        ?Rect $badge,
    ): void {
        $roleColor = $style->roleColor($item->role);
        $color = $item->enabled ? ($roleColor ?? $style->textColor) : $style->disabledColor;
        $valueColor = $item->enabled ? $style->valueColor : $style->disabledColor;
        $inset = $style->padding * 0.5;

        if ($focused) {
            $renderer->drawRoundedRect($row->x, $row->y, $row->width, $row->height, $style->cornerRadius, $roleColor ?? $style->focusColor);
            $renderer->drawRoundedRectOutline($row->x, $row->y, $row->width, $row->height, $style->cornerRadius, $style->accentColor, 2.0);
            $renderer->drawRect($row->x + 4.0, $row->y + 8.0, 4.0, $row->height - 16.0, $style->accentColor);
            $color = $style->focusTextColor;
            $valueColor = $style->focusTextColor;
        }

        $midY = $row->y + $row->height / 2.0;
        $renderer->setTextAlign(TextAlign::LEFT | TextAlign::MIDDLE);
        $labelX = $row->x + $inset + 12.0;
        if ($detail === null) {
            $label = $menu->labelOf($item);
            $renderer->drawText($label, $labelX, $midY, $style->textSize, $color);
            if ($style->strikeDisabled && !$item->enabled) {
                $width = $renderer->measureText($label, $style->textSize)->width;
                $renderer->drawLine(new Vec2($labelX, $midY), new Vec2($labelX + $width, $midY), $color, 2.0);
            }
        } else {
            self::drawRowText($renderer, $style, $item, $row, $detail, $labelX, $color, $focused);
        }

        $value = $menu->valueTextOf($item);
        if ($value !== '') {
            $renderer->setTextAlign(TextAlign::RIGHT | TextAlign::MIDDLE);
            $valueRight = $badge !== null ? $badge->x - 8.0 : ($button !== null ? $button->x : $row->right()) - $inset;
            $renderer->drawText($item->type === MenuItem::CHOICE ? "< $value >" : $value, $valueRight, $midY, $style->textSize, $valueColor);
        }

        if ($badge !== null) {
            self::drawBadge($renderer, $menu, $style, $item, $badge);
        }
    }

    /** Label lines and hint lines of a row that uses a second line or a plaque, as a block centred in the row. */
    private static function drawRowText(
        Renderer2DInterface $renderer,
        MenuStyle $style,
        MenuItem $item,
        Rect $row,
        MenuRowDetail $detail,
        float $labelX,
        \PHPolygon\Rendering\Color $color,
        bool $focused,
    ): void {
        $y = $row->y + ($row->height - $detail->contentHeight()) / 2.0;
        foreach ($detail->labelLines as $line) {
            $lineMid = $y + $detail->labelLineHeight / 2.0;
            $renderer->drawText($line, $labelX, $lineMid, $style->textSize, $color);
            if ($style->strikeDisabled && !$item->enabled && $line !== '') {
                $width = $renderer->measureText($line, $style->textSize)->width;
                $renderer->drawLine(new Vec2($labelX, $lineMid), new Vec2($labelX + $width, $lineMid), $color, 2.0);
            }
            $y += $detail->labelLineHeight;
        }
        if ($detail->hintLines === []) {
            return;
        }
        $y += MenuRowDetail::HINT_GAP;
        // The reason of a disabled row is meant to be read: hint colour, not the dimmed disabled colour.
        $hintColor = $focused ? $style->focusTextColor : $style->hintColor;
        foreach ($detail->hintLines as $line) {
            $renderer->drawText($line, $labelX, $y + $detail->hintLineHeight / 2.0, $style->effectiveHintSize(), $hintColor);
            $y += $detail->hintLineHeight;
        }
    }

    /** The plaque keeps its own panel backing, so it reads the same on a focused and a plain row. */
    private static function drawBadge(Renderer2DInterface $renderer, Menu $menu, MenuStyle $style, MenuItem $item, Rect $badge): void
    {
        $renderer->drawRoundedRect($badge->x, $badge->y, $badge->width, $badge->height, $style->cornerRadius, $style->panelColor);
        $renderer->drawRoundedRectOutline($badge->x, $badge->y, $badge->width, $badge->height, $style->cornerRadius, $style->badgeColor, 1.0);
        $renderer->setTextAlign(TextAlign::CENTER | TextAlign::MIDDLE);
        $renderer->drawText($menu->badgeOf($item), $badge->x + $badge->width / 2.0, $badge->y + $badge->height / 2.0, $style->effectiveBadgeSize(), $style->badgeColor);
    }

    /** The second button keeps its own dark backing, so it reads the same on a focused and a plain row. */
    private static function drawSecondary(Renderer2DInterface $renderer, Menu $menu, MenuStyle $style, MenuItem $item, Rect $button): void
    {
        $gap = 4.0;
        $x = $button->x + $gap;
        $y = $button->y + $gap;
        $w = $button->width - 2.0 * $gap;
        $h = $button->height - 2.0 * $gap;
        $renderer->drawRoundedRect($x, $y, $w, $h, $style->cornerRadius, $style->panelColor);
        $renderer->drawRoundedRectOutline($x, $y, $w, $h, $style->cornerRadius, $style->secondaryColor, 1.0);
        $renderer->setTextAlign(TextAlign::CENTER | TextAlign::MIDDLE);
        $renderer->drawText($menu->text((string) $item->secondaryLabel), $x + $w / 2.0, $y + $h / 2.0, $style->bodySize, $style->secondaryColor);
    }

    /** Header actions, footer strip, key legend, footer actions and info text. */
    private static function drawBars(Renderer2DInterface $renderer, Menu $menu, MenuStyle $style, MenuBarsLayout $bars): void
    {
        if ($bars->strip !== null && $style->footerBackColor !== null) {
            $renderer->drawRect($bars->strip->x, $bars->strip->y, $bars->strip->width, $bars->strip->height, $style->footerBackColor);
        }
        $size = $style->footerSize;
        $renderer->setFont($style->fontId);

        foreach ($bars->legend as $entry) {
            $cap = $entry['cap'];
            $renderer->drawRoundedRectOutline($cap->x, $cap->y, $cap->width, $cap->height, $style->cornerRadius, $style->footerKeyColor, 1.0);
            $renderer->setTextAlign(TextAlign::CENTER | TextAlign::MIDDLE);
            $renderer->drawText($entry['key'], $cap->x + $cap->width / 2.0, $cap->y + $cap->height / 2.0, $size, $style->footerKeyColor);
            $renderer->setTextAlign(TextAlign::LEFT | TextAlign::MIDDLE);
            foreach ($entry['lines'] as $i => $line) {
                $renderer->drawText($line, $entry['x'], $entry['y'] + ($i + 0.5) * $bars->lineHeight, $size, $style->footerColor);
            }
        }

        if ($bars->infoLines !== []) {
            $renderer->setTextAlign(TextAlign::RIGHT | TextAlign::MIDDLE);
            foreach ($bars->infoLines as $i => $line) {
                $renderer->drawText($line, $bars->infoRight, $bars->infoY + ($i + 0.5) * $bars->lineHeight, $size, $style->footerColor);
            }
        }

        foreach ([[MenuZone::Header, $menu->headerItems(), $bars->header], [MenuZone::Footer, $menu->footerItems(), $bars->footerActions]] as [$zone, $items, $rects]) {
            foreach ($items as $i => $item) {
                self::drawAction(
                    $renderer,
                    $menu,
                    $style,
                    $item,
                    $rects[$i],
                    $menu->zone() === $zone && $menu->barIndex($zone) === $i,
                    $bars->segments[$zone->value . ':' . $i] ?? [],
                );
            }
        }
    }

    /**
     * A header / footer action: a small button (label), a toggle (label and state) or a segmented choice ("DE | EN",
     * the current option underlined). Focus is the same fill, outline and contrast as a focused row.
     *
     * @param list<array{rect: Rect, text: string, value: string}> $segments
     */
    private static function drawAction(Renderer2DInterface $renderer, Menu $menu, MenuStyle $style, MenuItem $item, Rect $rect, bool $focused, array $segments): void
    {
        $size = $style->footerSize;
        $renderer->drawRoundedRect($rect->x, $rect->y, $rect->width, $rect->height, $style->cornerRadius, $focused ? $style->focusColor : $style->panelColor);
        if ($focused) {
            $renderer->drawRoundedRectOutline($rect->x, $rect->y, $rect->width, $rect->height, $style->cornerRadius, $style->accentColor, 2.0);
        } else {
            $renderer->drawRoundedRectOutline($rect->x, $rect->y, $rect->width, $rect->height, $style->cornerRadius, $style->panelBorderColor, 1.0);
        }
        $text = $focused ? $style->focusTextColor : ($item->enabled ? $style->textColor : $style->disabledColor);
        $renderer->setTextAlign(TextAlign::CENTER | TextAlign::MIDDLE);

        if ($segments !== []) {
            foreach ($segments as $k => $segment) {
                $r = $segment['rect'];
                $current = $item->value === $segment['value'];
                if ($k > 0) {
                    $renderer->drawLine(new Vec2($r->x, $r->y + 8.0), new Vec2($r->x, $r->bottom() - 8.0), $focused ? $style->focusTextColor : $style->panelBorderColor, 1.0);
                }
                $color = $focused ? $style->focusTextColor : ($current ? $style->textColor : $style->bodyColor);
                $renderer->drawText($segment['text'], $r->x + $r->width / 2.0, $r->y + $r->height / 2.0, $size, $color);
                if ($current) {
                    $w = $renderer->measureText($segment['text'], $size)->width;
                    $underline = $r->y + $r->height / 2.0 + $size * 0.8;
                    $renderer->drawLine(new Vec2($r->x + ($r->width - $w) / 2.0, $underline), new Vec2($r->x + ($r->width + $w) / 2.0, $underline), $focused ? $style->focusTextColor : $style->accentColor, 2.0);
                }
            }

            return;
        }

        $label = $menu->labelOf($item);
        if ($item->type === MenuItem::TOGGLE) {
            $label .= ': ' . $menu->valueTextOf($item);
        }
        $renderer->drawText($label, $rect->x + $rect->width / 2.0, $rect->y + $rect->height / 2.0, $size, $text);
    }
}
