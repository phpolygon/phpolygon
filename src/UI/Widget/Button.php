<?php

declare(strict_types=1);

namespace PHPolygon\UI\Widget;

use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Renderer2DInterface;
use PHPolygon\Rendering\TextAlign;
use PHPolygon\UI\UIStyle;

class Button extends Widget
{
    public const VARIANT_GHOST = 'ghost';
    public const VARIANT_PRIMARY = 'primary';
    public const VARIANT_SECONDARY = 'secondary';
    public const VARIANT_DANGER = 'danger';
    public const VARIANT_LINK = 'link';

    public string $label;
    public bool $hovered = false;
    public bool $pressed = false;

    /**
     * Horizontal label alignment: 'center' (default, for action buttons),
     * 'left' or 'right'. A full-width button used as a list row wants 'left' so
     * its text reads like a row rather than a centered caption.
     */
    public string $align = 'center';

    /**
     * When true the button draws no background/fill — only its label (if any).
     * Use for an invisible click target that covers a card: layer a flat,
     * fill-sized button over the card content so clicking anywhere on the card
     * fires the button, while the content (Labels, which are transparent to
     * hit-testing) shows through and stays visible.
     */
    public bool $flat = false;

    /**
     * Visual look: 'ghost' (default: transparent, filled on hover), 'primary'
     * (accent fill), 'secondary' (bordered), 'danger' (bordered in the danger
     * role colour) or 'link' (underlined accent text). An unknown value draws as
     * ghost. Sizing and padding are not affected; a layout sets those itself.
     */
    public string $variant = self::VARIANT_GHOST;

    public function __construct(string $label = '')
    {
        parent::__construct();
        $this->label = $label;
        $this->padding = EdgeInsets::symmetric(horizontal: 12.0, vertical: 6.0);
    }

    protected function focusableByDefault(): bool
    {
        return true;
    }

    public function measure(float $availableWidth, float $availableHeight, UIStyle $style): void
    {
        $style = $this->resolveStyle($style);
        // The label's own estimate: 0.62 of the font size per regular glyph, a
        // whole font size per full-width one. Counting every glyph as narrow made
        // auto-sized buttons with CJK labels too small, and a row of them overlapped.
        $textW = Label::textWidth($this->label, $style->fontSize);
        $textH = $style->fontSize;
        // A taller script needs its line box; the padding counts towards it.
        $tall = self::tallLine($this->label, $style->fontSize, $style->fontName);
        if ($tall !== null) {
            $textH = max($textH, $tall->pitch - $this->padding->vertical());
        }

        $this->measuredWidth = $this->sizing->fillWidth ? $availableWidth
            : ($this->sizing->width > 0 ? $this->sizing->width : $textW + $this->padding->horizontal());
        $this->measuredHeight = $this->sizing->fillHeight ? $availableHeight
            : ($this->sizing->height > 0 ? $this->sizing->height : $textH + $this->padding->vertical());
    }

    public function layout(UIStyle $style): void {}

    public function draw(Renderer2DInterface $renderer, UIStyle $style): void
    {
        $style = $this->resolveStyle($style);
        $b = $this->bounds;

        if (in_array($this->variant, [self::VARIANT_PRIMARY, self::VARIANT_SECONDARY, self::VARIANT_DANGER, self::VARIANT_LINK], true)) {
            $this->drawVariant($renderer, $style);

            return;
        }

        // Ghost buttons: transparent at rest, FILLED on hover (style hoverColor),
        // a touch brighter while pressed. Disabled and resting draw no fill —
        // only the (dimmed) label shows. `flat` never fills (invisible target).
        if (!$this->flat && $this->enabled) {
            $fill = $this->pressed ? $style->hoverColor->lighten(0.10)
                : ($this->hovered ? $style->hoverColor : null);
            if ($fill !== null) {
                $renderer->drawRoundedRect($b->x, $b->y, $b->width, $b->height, $style->borderRadius, $fill);
            }
        }

        if ($this->label === '') {
            return;
        }

        $this->drawLabel($renderer, $style, $this->enabled ? $style->textColor : $style->textColor->withAlpha(0.5));
    }

    /**
     * Fill, border and label of the non-ghost variants. `flat` suppresses fill
     * and border (an invisible click target) but never the label.
     */
    private function drawVariant(Renderer2DInterface $renderer, UIStyle $style): void
    {
        $b = $this->bounds;
        $fill = null;
        $border = null;
        $labelColor = $style->textColor;

        switch ($this->variant) {
            case self::VARIANT_PRIMARY:
                if ($this->enabled) {
                    $fill = $this->pressed ? $style->accentColor->lighten(0.16)
                        : ($this->hovered ? $style->accentColor->lighten(0.08) : $style->accentColor);
                    $labelColor = $style->onAccentColor;
                } else {
                    $fill = $style->disabledColor;
                    $labelColor = $style->disabledTextColor;
                }
                break;
            case self::VARIANT_SECONDARY:
                $border = $this->enabled ? $style->borderColor : $style->borderColor->withAlpha($style->borderColor->a * 0.5);
                $labelColor = $this->enabled ? $style->textColor : $style->textColor->withAlpha(0.5);
                if ($this->enabled && ($this->pressed || $this->hovered)) {
                    $fill = $this->pressed ? $style->hoverColor->lighten(0.10) : $style->hoverColor;
                }
                break;
            case self::VARIANT_DANGER:
                $border = $this->enabled ? $style->dangerColor : $style->dangerColor->withAlpha(0.5);
                $labelColor = $border;
                if ($this->enabled && ($this->pressed || $this->hovered)) {
                    $fill = $style->dangerColor->withAlpha($this->pressed ? 0.30 : 0.18);
                }
                break;
            case self::VARIANT_LINK:
                $labelColor = !$this->enabled ? $style->accentColor->withAlpha(0.5)
                    : ($this->pressed ? $style->accentColor->lighten(0.25)
                        : ($this->hovered ? $style->accentColor->lighten(0.15) : $style->accentColor));
                break;
        }

        if (!$this->flat) {
            if ($fill !== null) {
                $renderer->drawRoundedRect($b->x, $b->y, $b->width, $b->height, $style->borderRadius, $fill);
            }
            if ($border !== null) {
                // The renderer offers a stroked rounded rect, so the border is a
                // single outline call (no outer + inset rect pair needed).
                $renderer->drawRoundedRectOutline($b->x, $b->y, $b->width, $b->height, $style->borderRadius, $border, $style->borderWidth);
            }
        }

        if ($this->label === '') {
            return;
        }

        $this->drawLabel($renderer, $style, $labelColor);

        if ($this->variant === self::VARIANT_LINK) {
            $textW = min(Label::textWidth($this->label, $style->fontSize), $b->width);
            $ux = match ($this->align) {
                'left'  => $b->x + $this->padding->left,
                'right' => $b->x + $b->width - $this->padding->right - $textW,
                default => $b->x + ($b->width - $textW) / 2.0,
            };
            $uy = $b->y + $b->height / 2.0 + $style->fontSize / 2.0;
            $renderer->drawRect($ux, $uy, $textW, 1.0, $labelColor);
        }
    }

    private function drawLabel(Renderer2DInterface $renderer, UIStyle $style, Color $textColor): void
    {
        $b = $this->bounds;
        // Label is vertically centered; horizontal anchor follows $align. Set the
        // alignment explicitly — the renderer's text align is sticky global
        // state, so a sibling widget (or a prior immediate-mode draw) must not be
        // able to leave it elsewhere.
        [$hAlign, $tx] = match ($this->align) {
            'left'  => [TextAlign::LEFT,  $b->x + $this->padding->left],
            'right' => [TextAlign::RIGHT, $b->x + $b->width - $this->padding->right],
            default => [TextAlign::CENTER, $b->x + $b->width / 2.0],
        };
        $tall = self::tallLine($this->label, $style->fontSize, $style->fontName, $renderer);
        $shift = $tall !== null && $b->height >= $tall->pitch - 0.01 ? $tall->middleOffset() : 0.0;
        $renderer->setTextAlign($hAlign | TextAlign::MIDDLE);
        $renderer->drawText(
            $this->label,
            $tx,
            $b->y + $b->height / 2.0 + $shift,
            $style->fontSize,
            $textColor,
        );
    }
}
