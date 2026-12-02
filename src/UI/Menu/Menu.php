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

    private int $selected = -1;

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

    public function item(string $id): ?MenuItem
    {
        foreach ($this->items as $item) {
            if ($item->id === $id) {
                return $item;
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
    }

    /**
     * Enter / click / pad A on the selected row. An action fires its callback; a
     * toggle flips and a choice moves to its next option. A disabled selection
     * (nothing enabled) does nothing.
     */
    public function activate(): ?MenuEvent
    {
        $item = $this->selectedItem();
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
        $item = $this->selectedItem();
        if ($item === null || !$item->enabled || !$item->adjust($direction)) {
            return null;
        }

        return $this->fire($item, new MenuEvent(MenuEventKind::Change, $item->id, $item->value));
    }

    /** Delete / pad X / the row's second button: the selected row's secondary action, if it has one. */
    public function secondary(): ?MenuEvent
    {
        $item = $this->selectedItem();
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
