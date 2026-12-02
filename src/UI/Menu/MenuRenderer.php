<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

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
                self::drawRow($renderer, $menu, $style, $item, $layout->rows[$index], $index === $menu->selectedIndex());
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
        \PHPolygon\Math\Rect $row,
        bool $focused,
    ): void {
        $color = $item->enabled ? $style->textColor : $style->disabledColor;
        $valueColor = $item->enabled ? $style->valueColor : $style->disabledColor;
        $inset = $style->padding * 0.5;

        if ($focused) {
            $renderer->drawRoundedRect($row->x, $row->y, $row->width, $row->height, $style->cornerRadius, $style->focusColor);
            $renderer->drawRoundedRectOutline($row->x, $row->y, $row->width, $row->height, $style->cornerRadius, $style->accentColor, 2.0);
            $renderer->drawRect($row->x + 4.0, $row->y + 8.0, 4.0, $row->height - 16.0, $style->accentColor);
            $color = $style->focusTextColor;
            $valueColor = $style->focusTextColor;
        }

        $midY = $row->y + $row->height / 2.0;
        $renderer->setTextAlign(TextAlign::LEFT | TextAlign::MIDDLE);
        $renderer->drawText($menu->labelOf($item), $row->x + $inset + 12.0, $midY, $style->textSize, $color);

        $value = $menu->valueTextOf($item);
        if ($value !== '') {
            $renderer->setTextAlign(TextAlign::RIGHT | TextAlign::MIDDLE);
            $renderer->drawText($item->type === MenuItem::CHOICE ? "< $value >" : $value, $row->right() - $inset, $midY, $style->textSize, $valueColor);
        }
    }
}
