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
     * @return MenuLayout the geometry that was drawn; hand it to {@see MenuInput::process()} for mouse picking
     */
    public static function draw(Renderer2DInterface $renderer, Menu $menu, MenuStyle $style): MenuLayout
    {
        $layout = MenuLayout::compute($renderer, $menu, $style);
        $panel = $layout->panel;

        $renderer->saveState();
        try {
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

            foreach ($menu->items() as $index => $item) {
                $button = $layout->secondary[$index] ?? null;
                self::drawRow($renderer, $menu, $style, $item, $layout->rows[$index], $index === $menu->selectedIndex(), $button);
                if ($button !== null) {
                    self::drawSecondary($renderer, $menu, $style, $item, $button);
                }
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
        $label = $menu->labelOf($item);
        $labelX = $row->x + $inset + 12.0;
        $renderer->drawText($label, $labelX, $midY, $style->textSize, $color);
        if ($style->strikeDisabled && !$item->enabled) {
            $width = $renderer->measureText($label, $style->textSize)->width;
            $renderer->drawLine(new Vec2($labelX, $midY), new Vec2($labelX + $width, $midY), $color, 2.0);
        }

        $value = $menu->valueTextOf($item);
        if ($value !== '') {
            $renderer->setTextAlign(TextAlign::RIGHT | TextAlign::MIDDLE);
            $right = $button !== null ? $button->x : $row->right();
            $renderer->drawText($item->type === MenuItem::CHOICE ? "< $value >" : $value, $right - $inset, $midY, $style->textSize, $valueColor);
        }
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
}
