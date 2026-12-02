<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/** What a menu did in answer to one command; also handed to the item and menu callbacks. */
final class MenuEvent
{
    public function __construct(
        public readonly MenuEventKind $kind,
        public readonly ?string $itemId = null,
        public readonly bool|string|null $value = null,
    ) {}
}
