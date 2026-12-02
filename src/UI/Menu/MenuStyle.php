<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

use PHPolygon\Rendering\Color;

/**
 * Look of a menu: the game hands in its palette, fonts and sizes, the engine
 * keeps no brand values of its own (the defaults are a neutral dark theme).
 *
 * Sizes are logical pixels. To scale with the screen draw through a
 * {@see \PHPolygon\Rendering\ScaledRenderer2D} / {@see \PHPolygon\Runtime\ScaledInput}
 * pair on one {@see \PHPolygon\UI\UIScale}; the layout then works in logical pixels
 * and a row is never smaller than {@see MIN_HIT_SIZE} of them, which is 44 physical
 * pixels at 720p (UIScale::forScreen never goes below factor 1).
 */
final class MenuStyle
{
    /** Smallest row height and pointer target, in logical pixels. */
    public const MIN_HIT_SIZE = 44.0;

    public Color $panelColor;
    public Color $panelBorderColor;
    public Color $dimColor;
    public Color $titleColor;
    public Color $textColor;
    public Color $bodyColor;
    public Color $valueColor;
    public Color $disabledColor;
    /** Fill of the focused row. */
    public Color $focusColor;
    /** Text on the focused row; must contrast with {@see $focusColor} (see {@see focusContrast()}). */
    public Color $focusTextColor;
    /** Marker bar and outline of the focused row. */
    public Color $accentColor;
    /** Text and outline of a row's second button, drawn on {@see $panelColor} (focused rows too). */
    public Color $secondaryColor;
    /** Label of a {@see MenuRole::Confirm} row, and its fill when focused. */
    public Color $confirmColor;
    /** Label of a {@see MenuRole::Danger} row, and its fill when focused. */
    public Color $dangerColor;

    public function __construct(
        ?Color $panelColor = null,
        ?Color $panelBorderColor = null,
        ?Color $dimColor = null,
        ?Color $titleColor = null,
        ?Color $textColor = null,
        ?Color $bodyColor = null,
        ?Color $valueColor = null,
        ?Color $disabledColor = null,
        ?Color $focusColor = null,
        ?Color $focusTextColor = null,
        ?Color $accentColor = null,
        public string $fontId = '',
        public string $titleFontId = '',
        public float $titleSize = 34.0,
        public float $textSize = 24.0,
        public float $bodySize = 20.0,
        public float $itemHeight = 52.0,
        public float $itemGap = 6.0,
        public float $panelWidth = 520.0,
        public float $padding = 28.0,
        /** Distance of a left-placed panel from the screen edge. */
        public float $margin = 64.0,
        public float $cornerRadius = 6.0,
        public MenuPlacement $placement = MenuPlacement::Center,
        ?Color $secondaryColor = null,
        ?Color $confirmColor = null,
        ?Color $dangerColor = null,
        /** Strike through the label of disabled rows, so the state does not rely on colour alone. */
        public bool $strikeDisabled = false,
    ) {
        $this->panelColor = $panelColor ?? Color::rgba(16, 24, 32, 235);
        $this->panelBorderColor = $panelBorderColor ?? Color::rgba(80, 96, 112, 255);
        $this->dimColor = $dimColor ?? Color::rgba(0, 0, 0, 150);
        $this->titleColor = $titleColor ?? Color::rgba(240, 244, 248);
        $this->textColor = $textColor ?? Color::rgba(222, 230, 238);
        $this->bodyColor = $bodyColor ?? Color::rgba(180, 192, 204);
        $this->valueColor = $valueColor ?? Color::rgba(150, 200, 255);
        $this->disabledColor = $disabledColor ?? Color::rgba(112, 122, 132);
        $this->focusColor = $focusColor ?? Color::rgba(242, 177, 52);
        $this->focusTextColor = $focusTextColor ?? Color::rgba(16, 24, 32);
        $this->accentColor = $accentColor ?? Color::rgba(255, 255, 255);
        $this->secondaryColor = $secondaryColor ?? Color::rgba(255, 128, 116);
        $this->confirmColor = $confirmColor ?? Color::rgba(128, 214, 128);
        $this->dangerColor = $dangerColor ?? Color::rgba(255, 128, 116);
    }

    /** The colour of a role, or null for {@see MenuRole::Default} (the plain text / focus colours). */
    public function roleColor(MenuRole $role): ?Color
    {
        return match ($role) {
            MenuRole::Default => null,
            MenuRole::Confirm => $this->confirmColor,
            MenuRole::Danger => $this->dangerColor,
        };
    }

    /** Row height after the minimum hit size is applied. */
    public function effectiveItemHeight(): float
    {
        return max(self::MIN_HIT_SIZE, $this->itemHeight);
    }

    /** WCAG contrast ratio of the focused row's text on its fill (UI colours are sRGB values). */
    public function focusContrast(MenuRole $role = MenuRole::Default): float
    {
        return self::contrast($this->focusTextColor, $this->roleColor($role) ?? $this->focusColor);
    }

    /** WCAG contrast ratio between two sRGB-valued colours, 1.0 to 21.0. */
    public static function contrast(Color $a, Color $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private static function luminance(Color $c): float
    {
        $lin = $c->toLinear();

        return 0.2126 * $lin->r + 0.7152 * $lin->g + 0.0722 * $lin->b;
    }
}
