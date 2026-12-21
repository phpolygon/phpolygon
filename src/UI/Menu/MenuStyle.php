<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

use PHPolygon\Rendering\Color;
use PHPolygon\UI\TextScale;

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
    /** Second line of a row, on {@see $panelColor} (on a focused row the text takes {@see $focusTextColor} instead). */
    public Color $hintColor;
    /** Text and outline of a row's plaque, drawn on {@see $panelColor} (focused rows too). */
    public Color $badgeColor;
    /** Legend actions and info text of the footer. */
    public Color $footerColor;
    /** Key caps of the footer legend (text and outline). */
    public Color $footerKeyColor;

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
        /** Where the panel sits; null = {@see $placement} (left or centred, vertically centred). */
        public ?MenuAnchor $anchor = null,
        /** Screen edges kept clear (notch, overscan); the game supplies them, the engine has no platform query. */
        public MenuInsets $safeInsets = new MenuInsets(),
        /** Size of the second line of a row; 0 = 0.9 x {@see $bodySize}. */
        public float $hintSize = 0.0,
        /** Size of plaque text; 0 = 0.9 x {@see $bodySize}. */
        public float $badgeSize = 0.0,
        /** Size of footer legend, info text and header / footer actions; they sit on a 44 px high target. */
        public float $footerSize = 16.0,
        /** Distance of the header strip from the top and of the footer from the bottom of the usable screen. */
        public float $barMargin = 24.0,
        /** Gap between neighbouring header / footer actions and between legend entries. */
        public float $barGap = 12.0,
        ?Color $hintColor = null,
        ?Color $badgeColor = null,
        ?Color $footerColor = null,
        ?Color $footerKeyColor = null,
        /** Fill behind the footer strip; null = none (the footer then reads on whatever the backdrop is). */
        public ?Color $footerBackColor = null,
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
        $this->hintColor = $hintColor ?? $this->bodyColor;
        $this->badgeColor = $badgeColor ?? $this->bodyColor;
        $this->footerColor = $footerColor ?? $this->bodyColor;
        $this->footerKeyColor = $footerKeyColor ?? $this->textColor;
    }

    public function effectiveHintSize(): float
    {
        return $this->hintSize > 0.0 ? $this->hintSize : round($this->bodySize * 0.9);
    }

    public function effectiveBadgeSize(): float
    {
        return $this->badgeSize > 0.0 ? $this->badgeSize : round($this->bodySize * 0.9);
    }

    /**
     * The same style for the player's text size: type sizes, row height and panel width grow with the factor
     * ({@see TextScale}); padding, gaps and the 44 px minimum target do not shrink. Factor 1.0 returns this style
     * unchanged. Layouts here wrap, never cut, so the bigger text gets its room.
     */
    public function withTextScale(float|TextScale $scale): self
    {
        $factor = $scale instanceof TextScale ? $scale->factor : (new TextScale($scale))->factor;
        if ($factor === 1.0) {
            return $this;
        }
        $copy = clone $this;
        $copy->titleSize = $this->titleSize * $factor;
        $copy->textSize = $this->textSize * $factor;
        $copy->bodySize = $this->bodySize * $factor;
        $copy->itemHeight = $this->itemHeight * $factor;
        $copy->panelWidth = $this->panelWidth * $factor;
        $copy->hintSize = $this->effectiveHintSize() * $factor;
        $copy->badgeSize = $this->effectiveBadgeSize() * $factor;
        $copy->footerSize = $this->footerSize * $factor;

        return $copy;
    }

    /**
     * WCAG contrast of every text colour on the colour it is drawn over, by name, so a game can assert its palette
     * (>= 4.5 for text, >= 3 for large text and outlines). Text on a focused row is `focus`, on a plaque or a
     * second button the panel colour. The footer is measured against {@see $footerBackColor}, or the panel colour
     * when it has none: with no fill it reads on the backdrop, which the game has to check itself.
     *
     * @return array<string, float>
     */
    public function readability(): array
    {
        $footerBack = $this->footerBackColor ?? $this->panelColor;

        return [
            'title' => self::contrast($this->titleColor, $this->panelColor),
            'text' => self::contrast($this->textColor, $this->panelColor),
            'body' => self::contrast($this->bodyColor, $this->panelColor),
            'value' => self::contrast($this->valueColor, $this->panelColor),
            'disabled' => self::contrast($this->disabledColor, $this->panelColor),
            'hint' => self::contrast($this->hintColor, $this->panelColor),
            'badge' => self::contrast($this->badgeColor, $this->panelColor),
            'secondary' => self::contrast($this->secondaryColor, $this->panelColor),
            'confirm' => self::contrast($this->confirmColor, $this->panelColor),
            'danger' => self::contrast($this->dangerColor, $this->panelColor),
            'focus' => $this->focusContrast(),
            'footer' => self::contrast($this->footerColor, $footerBack),
            'footerKey' => self::contrast($this->footerKeyColor, $footerBack),
        ];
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
