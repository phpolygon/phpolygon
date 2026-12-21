<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/**
 * One menu screen: an ordered list of {@see MenuItem}s with a selection that
 * wraps around and skips disabled rows. Pure model, no drawing and no input
 * device; {@see MenuStack} routes commands to it, {@see MenuRenderer} draws it.
 */
final class Menu
{
    /** Shown for a toggle that is on / off. */
    public string $onLabel = 'On';
    public string $offLabel = 'Off';

    /** Overrides {@see MenuStyle::$placement} for this screen (dialogs are centred). */
    public ?MenuPlacement $placement = null;

    /** Dim the screen behind the panel (dialogs, pause overlays). */
    public bool $dimBackground = false;

    /** Overrides {@see MenuStyle::$anchor} (and the placement) for this screen. */
    public ?MenuAnchor $anchor = null;

    /** Key legend and info text at the bottom of the screen. */
    public ?MenuFooter $footer = null;

    private int $selected = -1;

    /** @var list<MenuItem> */
    private array $headerItems = [];

    /** @var list<MenuItem> */
    private array $footerItems = [];

    private MenuZone $zone = MenuZone::Rows;
    private int $headerSelected = 0;
    private int $footerSelected = 0;

    /**
     * @param list<MenuItem> $items
     * @param string $title heading above the rows
     * @param string $body wrapped text between heading and rows (dialogs)
     * @param (\Closure(MenuEvent): void)|null $onBack runs on Back; the stack pops the screen afterwards unless it is the root
     * @param (\Closure(string): string)|null $translate resolves locale keys: title, body, row labels, option labels
     *        and On/Off may each be a key or literal text (a key the translator does not know shows as written)
     */
    public function __construct(
        public readonly string $id,
        private array $items,
        public string $title = '',
        public string $body = '',
        public ?\Closure $onBack = null,
        public ?\Closure $translate = null,
    ) {
        $this->selected = $this->firstEnabled();
    }

    /** @return list<MenuItem> */
    public function items(): array
    {
        return $this->items;
    }

    /** An item by id: a row first, then a header or footer action. */
    public function item(string $id): ?MenuItem
    {
        foreach ([$this->items, $this->headerItems, $this->footerItems] as $items) {
            foreach ($items as $item) {
                if ($item->id === $id) {
                    return $item;
                }
            }
        }

        return null;
    }

    /** Selected row index, or -1 when every row is disabled. */
    public function selectedIndex(): int
    {
        return $this->selected;
    }

    public function selectedItem(): ?MenuItem
    {
        return $this->items[$this->selected] ?? null;
    }

    /** Select by index; a disabled or unknown row is ignored. Returns whether the selection is now there. */
    public function selectIndex(int $index): bool
    {
        if (!isset($this->items[$index]) || !$this->items[$index]->enabled) {
            return false;
        }
        $this->selected = $index;
        $this->zone = MenuZone::Rows;

        return true;
    }

    /**
     * Focusable actions in the strip above (header, right-aligned) or below (footer, next to the info text) the
     * panel: a language switch, credits. Items are the same {@see MenuItem}s as rows (action, toggle, choice) and
     * report the same events. Focus order: header actions, rows, footer actions; Tab / pad shoulder buttons move
     * between them ({@see cycleZone()}), Left / Right inside a strip, Up / Down back to the rows. A strip is one line
     * of actions (a choice is drawn as one segmented control): keep it to a few short ones, a choice with many
     * options belongs in a row.
     *
     * @param list<MenuItem> $items
     */
    public function setHeaderItems(array $items): void
    {
        $this->headerItems = $items;
        $this->headerSelected = $this->firstEnabledOf($items);
        $this->repairZone();
    }

    /** @param list<MenuItem> $items see {@see setHeaderItems()} */
    public function setFooterItems(array $items): void
    {
        $this->footerItems = $items;
        $this->footerSelected = $this->firstEnabledOf($items);
        $this->repairZone();
    }

    /** @return list<MenuItem> */
    public function headerItems(): array
    {
        return $this->headerItems;
    }

    /** @return list<MenuItem> */
    public function footerItems(): array
    {
        return $this->footerItems;
    }

    /** @return list<MenuItem> the items of a strip; the rows for {@see MenuZone::Rows} */
    public function itemsOf(MenuZone $zone): array
    {
        return match ($zone) {
            MenuZone::Header => $this->headerItems,
            MenuZone::Rows => $this->items,
            MenuZone::Footer => $this->footerItems,
        };
    }

    /** Whether the screen has any header or footer action (tells the input to poll the zone keys). */
    public function hasBars(): bool
    {
        return $this->headerItems !== [] || $this->footerItems !== [];
    }

    public function zone(): MenuZone
    {
        return $this->zone;
    }

    /** Index of the focused action inside the header / footer strip (the last one that had focus when it is not the zone). */
    public function barIndex(MenuZone $zone): int
    {
        return match ($zone) {
            MenuZone::Header => $this->headerSelected,
            MenuZone::Footer => $this->footerSelected,
            MenuZone::Rows => $this->selected,
        };
    }

    /** What has focus now: the selected row, or the focused header / footer action. */
    public function focusedItem(): ?MenuItem
    {
        return match ($this->zone) {
            MenuZone::Rows => $this->selectedItem(),
            MenuZone::Header => $this->headerItems[$this->headerSelected] ?? null,
            MenuZone::Footer => $this->footerItems[$this->footerSelected] ?? null,
        };
    }

    /** Focus a header / footer action. A disabled or unknown one is ignored; returns whether focus is there now. */
    public function focusBar(MenuZone $zone, int $index): bool
    {
        if ($zone === MenuZone::Rows) {
            return $this->focusRows();
        }
        $items = $this->itemsOf($zone);
        if (!isset($items[$index]) || !$items[$index]->enabled) {
            return false;
        }
        if ($zone === MenuZone::Header) {
            $this->headerSelected = $index;
        } else {
            $this->footerSelected = $index;
        }
        $this->zone = $zone;

        return true;
    }

    /** Give focus back to the rows (needs one enabled row). */
    public function focusRows(): bool
    {
        if ($this->selected < 0) {
            return false;
        }
        $this->zone = MenuZone::Rows;

        return true;
    }

    /**
     * Set a choice to $value (a click on one segment of a header / footer choice). Fires the change event only when
     * the value differs; a disabled or unknown item, or a value that is no option, does nothing.
     */
    public function choose(MenuItem $item, string $value): ?MenuEvent
    {
        if (!$item->enabled || !$item->setOption($value)) {
            return null;
        }

        return $this->fire($item, new MenuEvent(MenuEventKind::Change, $item->id, $item->value));
    }

    /** Left (-1) / right (+1) between the actions of the focused strip, wrapping. Returns whether focus moved. */
    public function moveBar(int $direction): bool
    {
        if ($this->zone === MenuZone::Rows || $direction === 0) {
            return false;
        }
        $items = $this->itemsOf($this->zone);
        $count = count($items);
        $index = $this->barIndex($this->zone);
        $step = $direction > 0 ? 1 : -1;
        for ($tries = 0; $tries < $count; $tries++) {
            $index = (($index + $step) % $count + $count) % $count;
            if ($items[$index]->enabled) {
                $moved = $index !== $this->barIndex($this->zone);
                $this->focusBar($this->zone, $index);

                return $moved;
            }
        }

        return false;
    }

    /**
     * Tab (+1) / Shift+Tab or pad shoulder (-1): next zone in the order header, rows, footer, wrapping, skipping
     * zones with nothing focusable. Returns whether focus moved.
     */
    public function cycleZone(int $direction): bool
    {
        $order = [MenuZone::Header, MenuZone::Rows, MenuZone::Footer];
        $available = array_values(array_filter($order, fn(MenuZone $z): bool => $this->zoneFocusable($z)));
        if (count($available) < 2 || $direction === 0) {
            return false;
        }
        $at = array_search($this->zone, $available, true);
        $at = $at === false ? 0 : $at;
        $next = $available[(($at + ($direction > 0 ? 1 : -1)) % count($available) + count($available)) % count($available)];
        $this->zone = $next;
        if ($next !== MenuZone::Rows && !($this->itemsOf($next)[$this->barIndex($next)]->enabled ?? false)) {
            $this->focusBar($next, $this->firstEnabledOf($this->itemsOf($next)));
        }

        return true;
    }

    public function select(string $id): bool
    {
        foreach ($this->items as $index => $item) {
            if ($item->id === $id) {
                return $this->selectIndex($index);
            }
        }

        return false;
    }

    /** Move the selection by one enabled row up (-1) or down (+1), wrapping at the ends. */
    public function moveSelection(int $direction): void
    {
        $count = count($this->items);
        if ($count === 0 || $direction === 0) {
            return;
        }
        $step = $direction > 0 ? 1 : -1;
        $index = $this->selected < 0 ? ($step > 0 ? -1 : 0) : $this->selected;
        for ($tries = 0; $tries < $count; $tries++) {
            $index = (($index + $step) % $count + $count) % $count;
            if ($this->items[$index]->enabled) {
                $this->selected = $index;

                return;
            }
        }
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $item = $this->item($id);
        if ($item === null) {
            return;
        }
        $item->enabled = $enabled;
        if (!($this->items[$this->selected] ?? null)?->enabled) {
            $this->selected = $this->firstEnabled();
        }
        if (!$enabled) {
            // A header / footer action that was focused cannot keep it.
            $focused = $this->focusedItem();
            if ($this->zone !== MenuZone::Rows && ($focused === null || !$focused->enabled)) {
                $this->zone = MenuZone::Rows;
            }
        }
    }

    /**
     * Enter / click / pad A on the selected row. An action fires its callback; a
     * toggle flips and a choice moves to its next option. A disabled selection
     * (nothing enabled) does nothing.
     */
    public function activate(): ?MenuEvent
    {
        $item = $this->focusedItem();
        if ($item === null || !$item->enabled) {
            return null;
        }
        if ($item->type === MenuItem::ACTION) {
            return $this->fire($item, new MenuEvent(MenuEventKind::Activate, $item->id));
        }

        // Right switches a toggle on and Left off; activating it flips whatever it is.
        return $this->adjust($item->type === MenuItem::TOGGLE && $item->value === true ? -1 : 1);
    }

    /** Left (-1) / right (+1) on a toggle or choice; other rows ignore it. */
    public function adjust(int $direction): ?MenuEvent
    {
        $item = $this->focusedItem();
        if ($item === null || !$item->enabled || !$item->adjust($direction)) {
            return null;
        }

        return $this->fire($item, new MenuEvent(MenuEventKind::Change, $item->id, $item->value));
    }

    /** Delete / pad X / the row's second button: the selected row's secondary action, if it has one. */
    public function secondary(): ?MenuEvent
    {
        $item = $this->focusedItem();
        if ($item === null || !$item->hasSecondary()) {
            return null;
        }
        $event = new MenuEvent(MenuEventKind::Secondary, $item->id);
        if ($item->secondaryCallback !== null) {
            ($item->secondaryCallback)($event);
        }

        return $event;
    }

    /** Escape / pad B. Runs {@see $onBack}; the stack decides whether the screen goes away. */
    public function back(): MenuEvent
    {
        $event = new MenuEvent(MenuEventKind::Back);
        if ($this->onBack !== null) {
            ($this->onBack)($event);
        }

        return $event;
    }

    /** Text of a row's label; a locale key is resolved, anything else shows as written. */
    public function labelOf(MenuItem $item): string
    {
        return $this->text($item->labelKey ?? $item->label);
    }

    /** Text of a row's second line (its hint, or the reason while it is disabled); empty when it has none. */
    public function hintOf(MenuItem $item): string
    {
        return $this->text($item->secondLine());
    }

    /** Text of a row's plaque; empty when it has none. */
    public function badgeOf(MenuItem $item): string
    {
        return $this->text($item->badge ?? '');
    }

    /** Text of a row's value: the On/Off labels, or the option's label (both may be locale keys). */
    public function valueTextOf(MenuItem $item): string
    {
        if ($item->type === MenuItem::CHOICE && is_string($item->value)) {
            $label = $item->optionLabels[$item->value] ?? null;

            // An option without a label is data (a locale code, a resolution), not a key.
            return $label === null ? $item->value : $this->text($label);
        }

        return $item->valueText($this->text($this->onLabel), $this->text($this->offLabel));
    }

    /** Resolve $text through the translator; unknown keys (translator returns the key or '') show as written. */
    public function text(string $text): string
    {
        if ($this->translate === null || $text === '') {
            return $text;
        }
        $translated = ($this->translate)($text);

        return $translated === '' ? $text : $translated;
    }

    private function fire(MenuItem $item, MenuEvent $event): MenuEvent
    {
        if ($item->callback !== null) {
            ($item->callback)($event);
        }

        return $event;
    }

    /** @param list<MenuItem> $items */
    private function firstEnabledOf(array $items): int
    {
        foreach ($items as $index => $item) {
            if ($item->enabled) {
                return $index;
            }
        }

        return 0;
    }

    private function zoneFocusable(MenuZone $zone): bool
    {
        if ($zone === MenuZone::Rows) {
            return $this->selected >= 0;
        }
        foreach ($this->itemsOf($zone) as $item) {
            if ($item->enabled) {
                return true;
            }
        }

        return false;
    }

    /** Back to the rows when the focused strip lost its items. */
    private function repairZone(): void
    {
        if ($this->zone !== MenuZone::Rows && !$this->zoneFocusable($this->zone)) {
            $this->zone = MenuZone::Rows;
        }
    }

    private function firstEnabled(): int
    {
        foreach ($this->items as $index => $item) {
            if ($item->enabled) {
                return $index;
            }
        }

        return -1;
    }
}
