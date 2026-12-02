<?php

declare(strict_types=1);

namespace PHPolygon\UI\Widget;

use PHPolygon\Math\Rect;
use PHPolygon\Math\Vec2;
use PHPolygon\Rendering\Renderer2DInterface;
use PHPolygon\Rendering\TextAlign;
use PHPolygon\UI\PopupPlacement;
use PHPolygon\UI\UIStyle;

/**
 * Overflow menu: a button ("..." by default) that opens a small popup list of
 * actions, for the secondary actions of a card or row.
 *
 * Picking an enabled item closes the popup and emits `item:<id>` and then
 * `click`, both with the {@see MenuButtonItem}; inside a {@see Repeater} the row
 * item(s) come first, as for a {@see Button}. The button itself emits no `click`
 * when it only opens the popup.
 *
 *   { "_widget": "PHPolygon\\UI\\Widget\\MenuButton",
 *     "items": {"$bind": "actions"}, "menuKey": {"$bind": "id"},
 *     "accessibleLabel": {"$bind": "actionsName"},
 *     "$on": {"click": "rowAction", "item:rename": "renameRow"} }
 *
 * The popup is drawn by {@see WidgetTree} above the whole tree, outside any
 * {@see ScrollView} clip. While it is open it owns the input: a release outside
 * only closes it, Escape closes it, and with keyboard navigation on the arrows,
 * Home / End, Enter / Space and Tab work it. The open state lives on the widget,
 * so it survives a host that builds a new tree every frame around a cached root.
 */
class MenuButton extends Button
{
    private const ROW_EXTRA = 14.0;
    private const ROW_PADDING = 12.0;
    private const POPUP_PADDING = 4.0;
    private const MIN_POPUP_WIDTH = 140.0;

    /**
     * The actions: arrays or objects with `id`, `label`, `enabled` (default true)
     * and `variant` ('default' or 'danger'), see {@see MenuButtonItem::from()}.
     * Bindable; inside a repeater row the path resolves against the row first.
     *
     * @var array<mixed>
     */
    public array $items = [];

    /**
     * Identity of what the actions act on, usually bound to the row's id. A
     * repeater reuses its widgets while the row count stays the same, so without
     * it an open popup would stay open when another row moves into its place.
     * The popup closes when this or the list of item ids changes.
     */
    public string $menuKey = '';

    /** Width of the popup; 0 fits the longest label. */
    public float $menuWidth = 0.0;

    public bool $open = false;

    /** The item the keyboard cursor is on while open, -1 when none. */
    public int $highlightedIndex = -1;

    private int $hoverIndex = -1;
    private float $menuScroll = 0.0;
    /** What the popup was opened for; null while closed, or opened by setting {@see $open}. */
    private ?string $openedFor = null;
    private ?Rect $area = null;
    private ?UIStyle $lastStyle = null;

    /** @param array<mixed> $items */
    public function __construct(string $label = '...', array $items = [])
    {
        parent::__construct($label);
        $this->items = $items;
        $this->padding = EdgeInsets::symmetric(horizontal: 8.0, vertical: 6.0);
    }

    /** @return list<MenuButtonItem> */
    public function menuItems(): array
    {
        $out = [];
        foreach ($this->items as $entry) {
            $item = MenuButtonItem::from($entry);
            if ($item !== null) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** Open the popup; false when there is nothing to show or the button is disabled. */
    public function openMenu(bool $highlightFirst = false): bool
    {
        if (!$this->enabled || $this->menuItems() === []) {
            return false;
        }
        $this->closeMenu();
        $this->open = true;
        $this->openedFor = $this->signature();
        if ($highlightFirst) {
            $this->highlightEdge(false);
        }

        return true;
    }

    public function closeMenu(): void
    {
        $this->open = false;
        $this->highlightedIndex = -1;
        $this->hoverIndex = -1;
        $this->menuScroll = 0.0;
        $this->openedFor = null;
    }

    /** Close a popup that no longer belongs to what it was opened for. */
    public function syncMenuState(): void
    {
        if (!$this->open) {
            return;
        }
        if (!$this->enabled || $this->menuItems() === []) {
            $this->closeMenu();

            return;
        }
        $this->openedFor ??= $this->signature();
        if ($this->openedFor !== $this->signature()) {
            $this->closeMenu();
        }
    }

    /** Move the keyboard cursor by one enabled item in the direction of $delta, wrapping around. */
    public function moveHighlight(int $delta): void
    {
        $items = $this->menuItems();
        $count = count($items);
        $step = $delta < 0 ? -1 : 1;
        $index = $this->highlightedIndex >= 0 ? $this->highlightedIndex : ($step > 0 ? -1 : $count);
        for ($tries = 0; $tries < $count; $tries++) {
            $index = (($index + $step) % $count + $count) % $count;
            if ($items[$index]->enabled) {
                $this->highlightedIndex = $index;
                $this->scrollToItem($index);

                return;
            }
        }
    }

    /** Put the keyboard cursor on the first (or last) enabled item. */
    public function highlightEdge(bool $last): void
    {
        $this->highlightedIndex = -1;
        $this->moveHighlight($last ? -1 : 1);
    }

    /** Mark the item under the pointer; disabled items are never marked. */
    public function hoverAt(Vec2 $point): void
    {
        $index = $this->itemIndexAt($point);
        $item = $index >= 0 ? ($this->menuItems()[$index] ?? null) : null;
        $this->hoverIndex = $item !== null && $item->enabled ? $index : -1;
    }

    /** The area the popup has to stay in, normally the tree's viewport. */
    public function placePopup(Rect $area): void
    {
        $this->area = $area;
        $this->menuScroll = max(0.0, min($this->menuScroll, $this->maxMenuScroll()));
    }

    /** Where the open popup is, null while closed or empty. */
    public function popupRect(): ?Rect
    {
        $count = count($this->menuItems());
        if (!$this->open || $count === 0) {
            return null;
        }
        $area = $this->area ?? new Rect(-1.0e6, -1.0e6, 2.0e6, 2.0e6);
        $rowH = $this->rowHeight();
        $width = $this->popupWidth();
        $full = $count * $rowH + 2.0 * self::POPUP_PADDING;
        $rect = PopupPlacement::place($this->bounds, $width, $full, $area);
        if ($rect->height < $full) {
            // Whole rows only, so no half row peeks past the edge.
            $rows = max(1.0, floor(($rect->height - 2.0 * self::POPUP_PADDING) / $rowH));
            $rect = PopupPlacement::place($this->bounds, $width, $rows * $rowH + 2.0 * self::POPUP_PADDING, $area);
        }

        return $rect;
    }

    /** The row of item $index in the open popup (it may lie outside a scrolled popup). */
    public function itemRect(int $index): Rect
    {
        $popup = $this->popupRect() ?? new Rect();
        $rowH = $this->rowHeight();

        return new Rect($popup->x, $popup->y + self::POPUP_PADDING + $index * $rowH - $this->menuScroll, $popup->width, $rowH);
    }

    /** The item at a point of the open popup, -1 when there is none. */
    public function itemIndexAt(Vec2 $point): int
    {
        $popup = $this->popupRect();
        if ($popup === null || !$popup->contains($point)
            || $point->y < $popup->y + self::POPUP_PADDING || $point->y >= $popup->bottom() - self::POPUP_PADDING) {
            return -1;
        }
        $index = (int) floor(($point->y - $popup->y - self::POPUP_PADDING + $this->menuScroll) / $this->rowHeight());

        return $index < count($this->menuItems()) ? $index : -1;
    }

    public function maxMenuScroll(): float
    {
        $popup = $this->popupRect();
        if ($popup === null) {
            return 0.0;
        }

        return max(0.0, count($this->menuItems()) * $this->rowHeight() - ($popup->height - 2.0 * self::POPUP_PADDING));
    }

    public function getMenuScroll(): float
    {
        return $this->menuScroll;
    }

    public function scrollMenuBy(float $delta): void
    {
        $this->menuScroll = max(0.0, min($this->menuScroll + $delta, $this->maxMenuScroll()));
    }

    public function measure(float $availableWidth, float $availableHeight, UIStyle $style): void
    {
        $this->lastStyle = $this->resolveStyle($style);
        parent::measure($availableWidth, $availableHeight, $style);
    }

    public function draw(Renderer2DInterface $renderer, UIStyle $style): void
    {
        $this->lastStyle = $this->resolveStyle($style);
        // The button keeps its hover look while its popup is open.
        $hovered = $this->hovered;
        $this->hovered = $hovered || $this->open;
        try {
            parent::draw($renderer, $style);
        } finally {
            $this->hovered = $hovered;
        }
    }

    /**
     * Draw the open popup. {@see WidgetTree} calls this after the whole tree, so
     * no later sibling or scroll clip covers it. No-op while closed.
     */
    public function drawPopup(Renderer2DInterface $renderer): void
    {
        $popup = $this->popupRect();
        if ($popup === null) {
            return;
        }
        $style = $this->metricsStyle();
        $renderer->drawRoundedRect($popup->x, $popup->y, $popup->width, $popup->height, $style->borderRadius, $style->backgroundColor->withAlpha(1.0));
        $renderer->drawRoundedRectOutline($popup->x, $popup->y, $popup->width, $popup->height, $style->borderRadius, $style->borderColor, $style->borderWidth);

        $top = $popup->y + self::POPUP_PADDING;
        $height = max(0.0, $popup->height - 2.0 * self::POPUP_PADDING);
        $renderer->pushScissor($popup->x, $top, $popup->width, $height);
        try {
            $renderer->setTextAlign(TextAlign::LEFT | TextAlign::MIDDLE);
            foreach ($this->menuItems() as $index => $item) {
                $row = $this->itemRect($index);
                if ($row->bottom() <= $top || $row->y >= $top + $height) {
                    continue;
                }
                $danger = $item->variant === MenuButtonItem::VARIANT_DANGER;
                if ($item->enabled && ($index === $this->hoverIndex || $index === $this->highlightedIndex)) {
                    $fill = $danger ? $style->dangerColor->withAlpha(0.18) : $style->hoverColor;
                    $renderer->drawRect($row->x + 1.0, $row->y, $row->width - 2.0, $row->height, $fill);
                }
                if ($index === $this->highlightedIndex) {
                    // A bar besides the fill, so the keyboard cursor does not rely on colour shade alone.
                    $renderer->drawRect($row->x + 1.0, $row->y, 3.0, $row->height, $danger ? $style->dangerColor : $style->accentColor);
                }
                // Dimmed like a disabled ghost button: the style's disabledTextColor is meant for a
                // disabled fill and is hard to read on the popup's own background.
                $color = !$item->enabled ? $style->textColor->withAlpha(0.4) : ($danger ? $style->dangerColor : $style->textColor);
                $renderer->drawText($item->label, $row->x + self::ROW_PADDING, $row->y + $row->height / 2.0, $style->fontSize, $color);
            }
        } finally {
            $renderer->popScissor();
        }

        $max = $this->maxMenuScroll();
        if ($max > 0.0) {
            $barH = max(12.0, $height * ($height / ($height + $max)));
            $barY = $top + ($height - $barH) * ($this->menuScroll / $max);
            $renderer->drawRoundedRect($popup->right() - 6.0, $barY, 4.0, $barH, 2.0, $style->borderColor->withAlpha(0.6));
        }
    }

    private function scrollToItem(int $index): void
    {
        $popup = $this->popupRect();
        if ($popup === null) {
            return;
        }
        $rowH = $this->rowHeight();
        $visible = $popup->height - 2.0 * self::POPUP_PADDING;
        $top = $index * $rowH;
        if ($top < $this->menuScroll) {
            $this->menuScroll = $top;
        } elseif ($top + $rowH > $this->menuScroll + $visible) {
            $this->menuScroll = $top + $rowH - $visible;
        }
        $this->menuScroll = max(0.0, min($this->menuScroll, $this->maxMenuScroll()));
    }

    private function signature(): string
    {
        return implode("\x1f", [$this->menuKey, ...array_map(static fn (MenuButtonItem $i): string => $i->id, $this->menuItems())]);
    }

    private function popupWidth(): float
    {
        if ($this->menuWidth > 0.0) {
            return $this->menuWidth;
        }
        $width = self::MIN_POPUP_WIDTH;
        foreach ($this->menuItems() as $item) {
            $width = max($width, Label::textWidth($item->label, $this->metricsStyle()->fontSize) + 2.0 * self::ROW_PADDING);
        }

        return $width;
    }

    private function rowHeight(): float
    {
        return $this->metricsStyle()->fontSize + self::ROW_EXTRA;
    }

    /** The style the button was last measured or drawn with: hit tests have none to pass in. */
    private function metricsStyle(): UIStyle
    {
        return $this->lastStyle ?? UIStyle::dark();
    }
}
