<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/**
 * Footer of a menu screen ({@see Menu::$footer}): a key legend on the left, an info text (version, build, status) on
 * the right. All texts are literal or locale keys, resolved through the menu's translator, and nothing is cut: a
 * longer language wraps the legend onto more lines and moves the info text to a line of its own.
 *
 * A game that supports a pad gives $padLegend as well; the one shown follows the last device the player used
 * ({@see MenuInput::device()}, passed to {@see MenuRenderer::draw()}). Focusable footer actions (a language switch)
 * are items of the menu itself, see {@see Menu::setFooterItems()}.
 */
final class MenuFooter
{
    /**
     * @param list<MenuLegendEntry> $legend keyboard (and mouse) legend
     * @param string $info right-aligned text, e.g. the version
     * @param list<MenuLegendEntry>|null $padLegend legend while the pad was used last; null = the keyboard legend
     */
    public function __construct(
        public array $legend = [],
        public string $info = '',
        public ?array $padLegend = null,
    ) {}

    /** @return list<MenuLegendEntry> */
    public function legendFor(?MenuInputDevice $device): array
    {
        return $device === MenuInputDevice::Pad && $this->padLegend !== null ? $this->padLegend : $this->legend;
    }
}
