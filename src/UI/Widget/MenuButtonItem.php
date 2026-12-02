<?php

declare(strict_types=1);

namespace PHPolygon\UI\Widget;

/**
 * One action of a {@see MenuButton}, as handed to the event that fires when the
 * player picks it.
 */
final class MenuButtonItem
{
    public const VARIANT_DEFAULT = 'default';
    public const VARIANT_DANGER = 'danger';

    public function __construct(
        /** Identifier the game tells actions apart by. */
        public readonly string $id,
        public readonly string $label,
        public readonly bool $enabled = true,
        /** 'default' or 'danger' (destructive actions); an unknown value draws as default. */
        public readonly string $variant = self::VARIANT_DEFAULT,
        /** The entry of {@see MenuButton::$items} this was read from, with whatever else the game put in it. */
        public readonly mixed $source = null,
    ) {}

    /**
     * Read an entry of an item list: an array or an object with `id`, `label`,
     * `enabled` and `variant` (public properties or zero-argument methods). A
     * missing label shows the id, a missing id is the label; an entry with
     * neither is no item (null).
     */
    public static function from(mixed $entry): ?self
    {
        if ($entry instanceof self) {
            return $entry;
        }
        $data = new DataWidgetContext($entry);
        $id = self::text($data->get('id'));
        $label = self::text($data->get('label'));
        if ($id === '' && $label === '') {
            return null;
        }
        $variant = self::text($data->get('variant'));

        return new self(
            $id !== '' ? $id : $label,
            $label !== '' ? $label : $id,
            (bool) ($data->get('enabled') ?? true),
            $variant !== '' ? $variant : self::VARIANT_DEFAULT,
            $entry,
        );
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
