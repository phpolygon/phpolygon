<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/**
 * Screen edges a menu keeps clear of: a notch, rounded corners, an overscan or title-safe margin. The engine has no
 * platform query for them, so the game hands the values in ({@see MenuStyle::$safeInsets}); zero everywhere (the
 * default) leaves the whole screen usable.
 */
final class MenuInsets
{
    public function __construct(
        public readonly float $top = 0.0,
        public readonly float $right = 0.0,
        public readonly float $bottom = 0.0,
        public readonly float $left = 0.0,
    ) {}

    public static function none(): self
    {
        return new self();
    }

    public static function uniform(float $inset): self
    {
        return new self($inset, $inset, $inset, $inset);
    }

    public function isZero(): bool
    {
        return $this->top === 0.0 && $this->right === 0.0 && $this->bottom === 0.0 && $this->left === 0.0;
    }
}
