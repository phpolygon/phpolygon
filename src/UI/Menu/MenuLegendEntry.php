<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/** One entry of a footer key legend: a key (or pad button) cap and what it does. Both are literal text or locale keys. */
final class MenuLegendEntry
{
    public function __construct(
        public readonly string $key,
        public readonly string $action,
    ) {}
}
