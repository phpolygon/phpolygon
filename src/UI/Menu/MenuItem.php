<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

use PHPolygon\Locale\LocaleManager;

/**
 * One row of a {@see Menu}: an action, an on/off toggle or a choice that cycles
 * through a fixed list of options. Every label (row and option) is literal text
 * or a locale key that the menu resolves through its translator.
 */
final class MenuItem
{
    public const ACTION = 'action';
    public const TOGGLE = 'toggle';
    public const CHOICE = 'choice';

    /** @var list<string> choice options (values) */
    public array $options = [];

    /** @var array<string, string> choice option value => shown text (a missing entry shows the value) */
    public array $optionLabels = [];

    public bool|string|null $value = null;

    public MenuRole $role = MenuRole::Default;

    /** Text (or locale key) of the row's second button; null = the row has none. */
    public ?string $secondaryLabel = null;

    /** @var (\Closure(MenuEvent): void)|null */
    public ?\Closure $secondaryCallback = null;

    /** @param (\Closure(MenuEvent): void)|null $callback fired on activation (action) or change (toggle, choice) */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public string $label,
        public ?string $labelKey = null,
        public bool $enabled = true,
        public ?\Closure $callback = null,
    ) {}

    /** @param (\Closure(MenuEvent): void)|null $onActivate */
    public static function action(string $id, string $label, ?\Closure $onActivate = null, bool $enabled = true): self
    {
        return new self($id, self::ACTION, $label, null, $enabled, $onActivate);
    }

    /** Same as {@see action()} with a locale key instead of literal text. @param (\Closure(MenuEvent): void)|null $onActivate */
    public static function actionKey(string $id, string $labelKey, ?\Closure $onActivate = null, bool $enabled = true): self
    {
        return new self($id, self::ACTION, $labelKey, $labelKey, $enabled, $onActivate);
    }

    /** @param (\Closure(MenuEvent): void)|null $onChange */
    public static function toggle(string $id, string $label, bool $value, ?\Closure $onChange = null, bool $enabled = true): self
    {
        $item = new self($id, self::TOGGLE, $label, null, $enabled, $onChange);
        $item->value = $value;

        return $item;
    }

    /**
     * @param list<string> $options values to cycle through, in order (at least one)
     * @param array<string, string> $optionLabels value => shown text
     * @param (\Closure(MenuEvent): void)|null $onChange gets the new option as {@see MenuEvent::$value}
     */
    public static function choice(
        string $id,
        string $label,
        array $options,
        string $selected,
        ?\Closure $onChange = null,
        array $optionLabels = [],
        bool $enabled = true,
    ): self {
        if ($options === []) {
            throw new \InvalidArgumentException("Choice item '$id' needs at least one option");
        }
        $item = new self($id, self::CHOICE, $label, null, $enabled, $onChange);
        $item->options = $options;
        $item->optionLabels = $optionLabels;
        $item->value = in_array($selected, $item->options, true) ? $selected : $item->options[0];

        return $item;
    }

    /**
     * Language picker: options are the locales the manager has loaded, the change
     * calls {@see LocaleManager::setLocale()}.
     *
     * @param array<string, string> $names locale code => display name ("de" => "Deutsch"); a missing code shows itself
     * @param (\Closure(MenuEvent): void)|null $then runs after the locale was set (reload fonts, re-save settings)
     */
    public static function localeChoice(string $id, string $label, LocaleManager $locales, array $names = [], ?\Closure $then = null): self
    {
        $available = $locales->getAvailableLocales();
        if ($available === []) {
            $available = [$locales->getLocale()];
        }

        return self::choice(
            $id,
            $label,
            $available,
            $locales->getLocale(),
            static function (MenuEvent $event) use ($locales, $then): void {
                if (is_string($event->value)) {
                    $locales->setLocale($event->value);
                }
                if ($then !== null) {
                    $then($event);
                }
            },
            $names,
            true,
        );
    }

    public function withRole(MenuRole $role): self
    {
        $this->role = $role;

        return $this;
    }

    /**
     * Give the row a second action: a button at its right end, the Delete key and pad X on the
     * selected row. Reported as {@see MenuEventKind::Secondary}. A disabled row offers none.
     *
     * @param (\Closure(MenuEvent): void)|null $onSecondary
     */
    public function withSecondary(string $label, ?\Closure $onSecondary = null): self
    {
        $this->secondaryLabel = $label;
        $this->secondaryCallback = $onSecondary;

        return $this;
    }

    /** Whether the secondary action can be used right now. */
    public function hasSecondary(): bool
    {
        return $this->enabled && $this->secondaryLabel !== null;
    }

    /** Text of the current value as the row shows it (empty for actions). */
    public function valueText(string $on = 'On', string $off = 'Off'): string
    {
        if ($this->type === self::TOGGLE) {
            return $this->value === true ? $on : $off;
        }
        if ($this->type === self::CHOICE && is_string($this->value)) {
            return $this->optionLabels[$this->value] ?? $this->value;
        }

        return '';
    }

    /** Moves a choice by $step options (wrapping) or sets a toggle (+1 on, -1 off). Returns whether the value changed. */
    public function adjust(int $step): bool
    {
        if ($this->type === self::TOGGLE) {
            $next = $step > 0;
            if ($this->value === $next) {
                return false;
            }
            $this->value = $next;

            return true;
        }
        if ($this->type === self::CHOICE && count($this->options) > 1) {
            $index = array_search($this->value, $this->options, true);
            $index = ($index === false ? 0 : $index) + $step;
            $count = count($this->options);
            $this->value = $this->options[(($index % $count) + $count) % $count];

            return true;
        }

        return false;
    }
}
