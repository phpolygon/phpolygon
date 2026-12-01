<?php

declare(strict_types=1);

namespace PHPolygon\UI;

use PHPolygon\Rendering\Color;

class UIStyle
{
    public function __construct(
        public Color $textColor = new Color(1.0, 1.0, 1.0, 1.0),
        public Color $backgroundColor = new Color(0.15, 0.15, 0.15, 0.9),
        public Color $borderColor = new Color(0.4, 0.4, 0.4, 1.0),
        public Color $hoverColor = new Color(0.25, 0.25, 0.25, 0.9),
        public Color $activeColor = new Color(0.35, 0.35, 0.35, 0.9),
        public Color $accentColor = new Color(0.26, 0.59, 0.98, 1.0),
        public Color $disabledColor = new Color(0.3, 0.3, 0.3, 0.5),
        public Color $disabledTextColor = new Color(0.5, 0.5, 0.5, 0.4),
        public float $fontSize = 16.0,
        public float $padding = 6.0,
        public float $buttonPaddingH = 16.0,
        public float $borderRadius = 4.0,
        public float $borderWidth = 1.0,
        public float $itemSpacing = 4.0,
        public string $fontName = 'default',
        /** Line height of wrapped widget text, as a factor of the font size. */
        public float $lineHeight = 1.3,
        /** Semantic role colour for destructive actions and error states. */
        public Color $dangerColor = new Color(1.0, 0.44, 0.40, 1.0),
        /** Semantic role colour for success and positive states. */
        public Color $successColor = new Color(0.20, 0.88, 0.46, 1.0),
        /** Semantic role colour for warnings and caution states. */
        public Color $warningColor = new Color(0.91, 0.71, 0.30, 1.0),
        /** Semantic role colour for neutral information. */
        public Color $infoColor = new Color(0.42, 0.71, 1.0, 1.0),
        /** Ink drawn on top of an accent-coloured fill (primary buttons, chips). */
        public Color $onAccentColor = new Color(0.03, 0.07, 0.04, 1.0),
    ) {}

    /**
     * This style with the font size multiplied by the player's text-size factor
     * (see AccessibilitySettings::$textScale). Factor 1.0 returns the same
     * object, so a tree that never changes the factor lays out exactly as before.
     * Only the font size changes: paddings and borders stay, so widgets that size
     * themselves from their text grow and fixed-size ones do not.
     */
    public function withTextScale(float $factor): self
    {
        if ($factor === 1.0) {
            return $this;
        }
        $scaled = clone $this;
        $scaled->fontSize = $this->fontSize * $factor;

        return $scaled;
    }

    public static function dark(): self
    {
        return new self();
    }

    public static function light(): self
    {
        return new self(
            textColor: new Color(0.1, 0.1, 0.1, 1.0),
            backgroundColor: new Color(0.92, 0.92, 0.92, 0.95),
            borderColor: new Color(0.7, 0.7, 0.7, 1.0),
            hoverColor: new Color(0.85, 0.85, 0.85, 0.95),
            activeColor: new Color(0.78, 0.78, 0.78, 0.95),
            accentColor: new Color(0.2, 0.47, 0.84, 1.0),
            dangerColor: new Color(0.80, 0.18, 0.16, 1.0),
            successColor: new Color(0.10, 0.60, 0.30, 1.0),
            warningColor: new Color(0.72, 0.48, 0.05, 1.0),
            infoColor: new Color(0.12, 0.45, 0.82, 1.0),
            onAccentColor: new Color(1.0, 1.0, 1.0, 1.0),
        );
    }
}
