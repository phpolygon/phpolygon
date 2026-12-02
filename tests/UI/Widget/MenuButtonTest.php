<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Widget;

use PHPUnit\Framework\TestCase;
use PHPolygon\Command\Command;
use PHPolygon\Command\CommandBus;
use PHPolygon\Command\CommandRegistry;
use PHPolygon\Math\Vec2;
use PHPolygon\Testing\ScriptedInput;
use PHPolygon\UI\UIStyle;
use PHPolygon\UI\Widget\Button;
use PHPolygon\UI\Widget\CommandWidgetContext;
use PHPolygon\UI\Widget\DataWidgetContext;
use PHPolygon\UI\Widget\EdgeInsets;
use PHPolygon\UI\Widget\FocusState;
use PHPolygon\UI\Widget\MenuButton;
use PHPolygon\UI\Widget\MenuButtonItem;
use PHPolygon\UI\Widget\Repeater;
use PHPolygon\UI\Widget\ScrollView;
use PHPolygon\UI\Widget\Sizing;
use PHPolygon\UI\Widget\TabView;
use PHPolygon\UI\Widget\VBox;
use PHPolygon\UI\Widget\Widget;
use PHPolygon\UI\Widget\WidgetCodeGenerator;
use PHPolygon\UI\Widget\WidgetContext;
use PHPolygon\UI\Widget\WidgetSerializer;
use PHPolygon\UI\Widget\WidgetTree;

/**
 * The overflow menu: a button opening a popup of actions above the whole tree,
 * working in a host that builds a new WidgetTree every frame around a cached root.
 */
class MenuButtonTest extends TestCase
{
    private const KEY_SPACE = 32;
    private const KEY_ESCAPE = 256;
    private const KEY_ENTER = 257;
    private const KEY_TAB = 258;
    private const KEY_DOWN = 264;
    private const KEY_UP = 265;
    private const KEY_END = 269;

    private ScriptedInput $input;
    private WidgetTestHelper $renderer;
    private FocusState $focus;
    private bool $keyboard = false;
    private ?WidgetContext $context = null;

    /** @var list<array<int, mixed>> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->input = new ScriptedInput();
        $this->renderer = new WidgetTestHelper();
        $this->focus = new FocusState();
        $this->keyboard = false;
        $this->context = null;
        $this->calls = [];
    }

    /** @return list<array<string, mixed>> */
    private function items(): array
    {
        return [
            ['id' => 'rename', 'label' => 'Rename'],
            ['id' => 'archive', 'label' => 'Archive', 'enabled' => false],
            ['id' => 'delete', 'label' => 'Delete', 'variant' => 'danger'],
        ];
    }

    private function menu(): MenuButton
    {
        $menu = new MenuButton('...', $this->items());
        $menu->sizing = Sizing::fixed(30, 24);
        $menu->on('click', function (MenuButtonItem $item): void {
            $this->calls[] = ['click', $item->id];
        });

        return $menu;
    }

    /** A new tree over the same root, as a host that rebuilds every frame does. */
    private function tree(Widget $root): WidgetTree
    {
        $tree = new WidgetTree($root, $this->renderer, $this->input, 400, 600, UIStyle::dark(), focusState: $this->focus);
        $tree->setKeyboardNavigation($this->keyboard);
        if ($this->context !== null) {
            $tree->bind($this->context);
        }

        return $tree;
    }

    private function frame(Widget $root): WidgetTree
    {
        $tree = $this->tree($root);
        $this->renderer->reset();
        $this->input->unsuppress();
        $tree->update();
        $this->input->endFrame();

        return $tree;
    }

    private function pressAndRelease(Widget $root, Vec2 $at): void
    {
        $this->input->setMouse($at->x, $at->y)->clickMouse();
        $this->frame($root);
        $this->input->releaseMouse();
        $this->frame($root);
    }

    private function center(Widget $widget): Vec2
    {
        $b = $widget->getBounds();

        return new Vec2($b->x + $b->width / 2, $b->y + $b->height / 2);
    }

    private function itemCenter(MenuButton $menu, int $index): Vec2
    {
        $r = $menu->itemRect($index);

        return new Vec2($r->x + $r->width / 2, $r->y + $r->height / 2);
    }

    private function key(Widget $root, int $key): void
    {
        $this->input->press($key);
        $this->frame($root);
        $this->input->release($key);
        $this->input->endFrame();
    }

    private function drawn(string $text): int
    {
        foreach ($this->renderer->calls as $i => $call) {
            if ($call['method'] === 'drawText' && ($call['args'][0] ?? null) === $text) {
                return $i;
            }
        }

        return -1;
    }

    private function rootWith(Widget ...$children): VBox
    {
        $root = new VBox();
        foreach ($children as $child) {
            $root->addChild($child);
        }

        return $root;
    }

    /** A short scroll view with the menu on top and enough below it to scroll. */
    private function scrollingMenu(MenuButton $menu): ScrollView
    {
        $filler = new VBox();
        $filler->sizing = Sizing::fixed(300, 500);
        $scroll = new ScrollView();
        $scroll->sizing = Sizing::fixed(300, 100);
        $scroll->addChild($menu);
        $scroll->addChild($filler);

        return $scroll;
    }

    // ── Pointer ──────────────────────────────────────────────────

    public function testClickOpensAndPickingAnItemEmitsItAcrossRebuiltTrees(): void
    {
        $menu = $this->menu();
        $root = $this->rootWith($menu);
        $this->frame($root);

        $this->pressAndRelease($root, $this->center($menu));
        $this->assertTrue($menu->open);
        $this->assertSame([], $this->calls, 'opening is not a click on an item');
        $this->frame($root);
        $this->assertTrue($menu->open, 'stays open over rebuilt trees');
        $this->assertGreaterThanOrEqual(0, $this->drawn('Rename'));

        $this->pressAndRelease($root, $this->itemCenter($menu, 2));
        $this->assertSame([['click', 'delete']], $this->calls);
        $this->assertFalse($menu->open);
    }

    public function testDisabledItemDoesNothingAndKeepsTheMenuOpen(): void
    {
        $menu = $this->menu();
        $root = $this->rootWith($menu);
        $this->frame($root);
        $this->pressAndRelease($root, $this->center($menu));

        $this->pressAndRelease($root, $this->itemCenter($menu, 1));

        $this->assertSame([], $this->calls);
        $this->assertTrue($menu->open);
    }

    public function testOutsideClickClosesAndDoesNotReachWhatIsUnderIt(): void
    {
        $menu = $this->menu();
        $below = new Button('Below');
        $below->sizing = Sizing::fixed(80, 30);
        $below->margins(new EdgeInsets(200.0, 0.0, 0.0, 0.0));
        $below->on('click', function (): void {
            $this->calls[] = ['below'];
        });
        $root = $this->rootWith($menu, $below);
        $this->frame($root);
        $this->pressAndRelease($root, $this->center($menu));

        $this->pressAndRelease($root, $this->center($below));

        $this->assertFalse($menu->open);
        $this->assertSame([], $this->calls);

        $this->pressAndRelease($root, $this->center($below));
        $this->assertSame([['below']], $this->calls, 'the next click works again');
    }

    public function testClickOnTheButtonClosesItsOpenMenu(): void
    {
        $menu = $this->menu();
        $root = $this->rootWith($menu);
        $this->frame($root);
        $this->pressAndRelease($root, $this->center($menu));
        $this->pressAndRelease($root, $this->center($menu));

        $this->assertFalse($menu->open);
    }

    public function testAnotherMenuButtonOpensDirectlyAndOnlyOneStaysOpen(): void
    {
        $first = $this->menu();
        $second = $this->menu();
        $second->margins(new EdgeInsets(200.0, 0.0, 0.0, 0.0));
        $root = $this->rootWith($first, $second);
        $this->frame($root);
        $this->pressAndRelease($root, $this->center($first));

        $this->pressAndRelease($root, $this->center($second));

        $this->assertFalse($first->open);
        $this->assertTrue($second->open);
    }

    public function testDisabledButtonAndEmptyListDoNotOpen(): void
    {
        $disabled = $this->menu();
        $disabled->enabled = false;
        $empty = new MenuButton();
        $empty->sizing = Sizing::fixed(30, 24);
        $root = $this->rootWith($disabled, $empty);
        $this->frame($root);

        $this->pressAndRelease($root, $this->center($disabled));
        $this->pressAndRelease($root, $this->center($empty));

        $this->assertFalse($disabled->open);
        $this->assertFalse($empty->open);
    }

    // ── Escape ───────────────────────────────────────────────────

    public function testEscapeClosesWithoutKeyboardNavigation(): void
    {
        $menu = $this->menu();
        $root = $this->rootWith($menu);
        $this->frame($root);
        $this->pressAndRelease($root, $this->center($menu));

        $this->input->press(self::KEY_ESCAPE);
        $this->frame($root);

        $this->assertFalse($menu->open);
    }

    public function testEscapeIsNotReadWhileNoMenuIsOpen(): void
    {
        $input = new class extends ScriptedInput {
            public int $escapeReads = 0;

            public function isKeyPressed(int $key): bool
            {
                $this->escapeReads += $key === 256 ? 1 : 0;

                return parent::isKeyPressed($key);
            }
        };
        $this->input = $input;
        $root = $this->rootWith($this->menu());

        $this->key($root, self::KEY_ESCAPE);

        $this->assertSame(0, $input->escapeReads);
    }

    // ── Keyboard ─────────────────────────────────────────────────

    public function testKeyboardOpensSkipsDisabledItemsAndPicks(): void
    {
        $this->keyboard = true;
        $menu = $this->menu();
        $root = $this->rootWith($menu);

        $this->key($root, self::KEY_TAB);
        $this->key($root, self::KEY_ENTER);
        $this->assertTrue($menu->open);
        $this->assertSame(0, $menu->highlightedIndex);

        $this->key($root, self::KEY_DOWN);
        $this->assertSame(2, $menu->highlightedIndex, 'the disabled item is skipped');
        $this->key($root, self::KEY_DOWN);
        $this->assertSame(0, $menu->highlightedIndex, 'wraps');
        $this->key($root, self::KEY_UP);
        $this->assertSame(2, $menu->highlightedIndex);

        $this->key($root, self::KEY_ENTER);
        $this->assertSame([['click', 'delete']], $this->calls);
        $this->assertFalse($menu->open);
        $this->assertSame($menu, $this->focus->widget, 'focus stays on the button');
    }

    public function testDownAndSpaceOpenEndJumpsAndEscapeKeepsFocus(): void
    {
        $this->keyboard = true;
        $menu = $this->menu();
        $root = $this->rootWith($menu);
        $this->key($root, self::KEY_TAB);

        $this->key($root, self::KEY_DOWN);
        $this->assertTrue($menu->open);
        $this->key($root, self::KEY_END);
        $this->assertSame(2, $menu->highlightedIndex);
        $this->key($root, self::KEY_ESCAPE);
        $this->assertFalse($menu->open);
        $this->assertSame($menu, $this->focus->widget);

        $this->key($root, self::KEY_SPACE);
        $this->assertTrue($menu->open);
    }

    public function testTabClosesAndMovesFocusOn(): void
    {
        $this->keyboard = true;
        $menu = $this->menu();
        $next = new Button('Next');
        $root = $this->rootWith($menu, $next);
        $this->key($root, self::KEY_TAB);
        $this->key($root, self::KEY_ENTER);

        $this->key($root, self::KEY_TAB);

        $this->assertFalse($menu->open);
        $this->assertSame($next, $this->focus->widget);
    }

    // ── Overlay ──────────────────────────────────────────────────

    public function testPopupIsDrawnAfterAndOutsideTheEnclosingScrollView(): void
    {
        $menu = $this->menu();
        $scroll = new ScrollView();
        $scroll->sizing = Sizing::fixed(300, 40);
        $scroll->addChild($menu);
        $root = $this->rootWith($scroll);
        $this->frame($root);
        $this->pressAndRelease($root, $this->center($menu));
        $this->frame($root);

        $popup = $menu->popupRect();
        $this->assertNotNull($popup);
        $this->assertGreaterThan($scroll->getBounds()->bottom(), $popup->bottom(), 'reaches beyond the scroll view');

        $depth = 0;
        $depthAtItem = null;
        foreach ($this->renderer->calls as $call) {
            $depth += match ($call['method']) {
                'pushScissor' => 1,
                'popScissor' => -1,
                default => 0,
            };
            if ($call['method'] === 'drawText' && $call['args'][0] === 'Delete') {
                $depthAtItem = $depth;
            }
        }
        $this->assertSame(1, $depthAtItem, 'only the popup\'s own clip is active');

        $this->pressAndRelease($root, $this->itemCenter($menu, 2));
        $this->assertSame([['click', 'delete']], $this->calls, 'clickable outside the scroll view');
    }

    public function testScrollingTheButtonOutOfViewClosesTheMenu(): void
    {
        $menu = $this->menu();
        $scroll = $this->scrollingMenu($menu);
        $root = $this->rootWith($scroll);
        $this->frame($root);
        $this->pressAndRelease($root, $this->center($menu));
        $this->assertTrue($menu->open);

        $scroll->setScrollY(200);
        $this->frame($root);
        $this->frame($root);

        $this->assertFalse($menu->open);
    }

    public function testWheelOutsideThePopupClosesAndScrolls(): void
    {
        $menu = $this->menu();
        $scroll = $this->scrollingMenu($menu);
        $root = $this->rootWith($scroll);
        $this->frame($root);
        $this->pressAndRelease($root, $this->center($menu));

        $this->input->setMouse(280, 90)->setScroll(0, -1);
        $this->frame($root);

        $this->assertFalse($menu->open);
        $this->assertSame(30.0, $scroll->getScrollY());
    }

    public function testMenuOnAHiddenTabCloses(): void
    {
        $menu = $this->menu();
        $tabs = new TabView();
        $tabs->addChild($this->rootWith($menu));
        $tabs->addChild(new VBox());
        $root = $this->rootWith($tabs);
        $this->frame($root);
        $this->pressAndRelease($root, $this->center($menu));
        $this->assertTrue($menu->open);

        $tabs->selectedIndex = 1;
        $this->frame($root);

        $this->assertFalse($menu->open);
        $this->assertSame(-1, $this->drawn('Rename'));
    }

    public function testLongMenuIsClampedToTheViewportAndScrolls(): void
    {
        $items = [];
        for ($i = 0; $i < 60; $i++) {
            $items[] = ['id' => "a$i", 'label' => "Action $i"];
        }
        $this->keyboard = true;
        $menu = new MenuButton('...', $items);
        $root = $this->rootWith($menu);
        $this->key($root, self::KEY_TAB);
        $this->key($root, self::KEY_ENTER);

        $popup = $menu->popupRect();
        $this->assertNotNull($popup);
        $this->assertLessThanOrEqual(600.0, $popup->bottom());
        $this->assertGreaterThan(0.0, $menu->maxMenuScroll());

        $this->key($root, self::KEY_END);
        $this->assertSame($menu->maxMenuScroll(), $menu->getMenuScroll());
        $this->assertSame(59, $menu->itemIndexAt($this->itemCenter($menu, 59)));
    }

    // ── Data binding ─────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function layout(): array
    {
        return [
            '_widget' => VBox::class,
            'children' => [[
                '_widget' => Repeater::class,
                '$each' => 'cards',
                'template' => [
                    '_widget' => MenuButton::class,
                    'items' => ['$bind' => 'actions'],
                    'menuKey' => ['$bind' => 'cardId'],
                    'accessibleLabel' => ['$bind' => 'menuName'],
                    '$on' => ['click' => 'cardAction', 'item:delete' => 'deleteCard'],
                ],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    private function card(int $id): array
    {
        return ['cardId' => $id, 'menuName' => "Actions of card $id", 'actions' => $this->items()];
    }

    private function firstRowMenu(Widget $root): MenuButton
    {
        $menu = $root->getChildren()[0]->getChildren()[0];
        $this->assertInstanceOf(MenuButton::class, $menu);

        return $menu;
    }

    public function testRepeaterRowAndPickedItemReachTheHandlers(): void
    {
        $this->context = new DataWidgetContext(['cards' => [$this->card(7)]], [
            'cardAction' => function (array $card, MenuButtonItem $item): void {
                $this->calls[] = ['cardAction', $card['cardId'], $item->id, $item->variant];
            },
            'deleteCard' => function (array $card, MenuButtonItem $item): void {
                $this->calls[] = ['deleteCard', $card['cardId'], $item->id];
            },
        ]);
        $root = (new WidgetSerializer())->fromArray($this->layout());
        $this->frame($root);
        $menu = $this->firstRowMenu($root);
        $this->assertSame('...', $menu->label);
        $this->assertSame('Actions of card 7', $menu->accessibleLabel);

        $this->pressAndRelease($root, $this->center($menu));
        $this->pressAndRelease($root, $this->itemCenter($menu, 2));

        $this->assertSame([['deleteCard', 7, 'delete'], ['cardAction', 7, 'delete', 'danger']], $this->calls);
    }

    public function testRecycledRowForAnotherCardClosesItsMenu(): void
    {
        $data = new \stdClass();
        $data->cards = [$this->card(1), $this->card(2)];
        $this->context = new DataWidgetContext($data);
        $root = (new WidgetSerializer())->fromArray($this->layout());
        $this->frame($root);
        $menu = $this->firstRowMenu($root);
        $this->pressAndRelease($root, $this->center($menu));
        $this->assertTrue($menu->open);

        $data->cards = [$this->card(2), $this->card(1)];
        $this->frame($root);

        $this->assertSame($menu, $this->firstRowMenu($root), 'the widget was recycled');
        $this->assertFalse($menu->open);
    }

    public function testCommandTakesItsDataFromTheRowNotTheItem(): void
    {
        $registry = new CommandRegistry();
        $registry->register(MenuTestDelete::class);
        $deleted = new \ArrayObject();
        $this->context = new CommandWidgetContext(
            new DataWidgetContext(['cards' => [['id' => 42, 'actions' => $this->items()]]]),
            $registry,
            new CommandBus(
                check: static fn (object $state, Command $command) => null,
                apply: static function (object $state, Command $command): void {
                    assert($state instanceof \ArrayObject && $command instanceof MenuTestDelete);
                    $state->append($command->id);
                },
                refused: static function (): void {},
            ),
            $deleted,
        );
        $layout = $this->layout();
        $layout['children'][0]['template'] = [
            '_widget' => MenuButton::class,
            'items' => ['$bind' => 'actions'],
            '$on' => ['item:delete' => 'cmd:test.menu_delete'],
        ];
        $root = (new WidgetSerializer())->fromArray($layout);
        $this->frame($root);
        $menu = $this->firstRowMenu($root);

        $this->pressAndRelease($root, $this->center($menu));
        $this->pressAndRelease($root, $this->itemCenter($menu, 2));

        $this->assertSame([42], $deleted->getArrayCopy());
    }

    public function testSerializerRoundTripKeepsItemsAndDropsRuntimeState(): void
    {
        $menu = new MenuButton('More', [...$this->items(), new MenuButtonItem('copy', 'Copy')]);
        $menu->open = true;
        $menu->highlightedIndex = 1;
        $serializer = new WidgetSerializer();

        $data = $serializer->toArray($menu);

        $this->assertArrayNotHasKey('open', $data);
        $this->assertArrayNotHasKey('highlightedIndex', $data);
        $copy = $serializer->fromArray($data);
        $this->assertInstanceOf(MenuButton::class, $copy);
        $this->assertSame('More', $copy->label);
        $this->assertSame(['rename', 'archive', 'delete', 'copy'], array_map(fn (MenuButtonItem $i) => $i->id, $copy->menuItems()));
        $this->assertFalse($copy->menuItems()[1]->enabled);
        $this->assertSame('danger', $copy->menuItems()[2]->variant);
    }

    public function testGeneratedCodeBuildsTheSameWidget(): void
    {
        $serializer = new WidgetSerializer();
        $menu = new MenuButton('More', $this->items());
        $menu->bindings = ['menuKey' => 'cardId'];
        $menu->eventBindings = ['item:delete' => 'deleteCard'];
        $class = 'GeneratedMenuLayout' . bin2hex(random_bytes(6));

        $code = (new WidgetCodeGenerator())->generate($serializer->toArray($menu), $class);
        $file = sys_get_temp_dir() . '/' . $class . '.php';
        file_put_contents($file, $code);
        try {
            require $file;
        } finally {
            unlink($file);
        }

        $this->assertSame($serializer->toArray($menu), $serializer->toArray($class::build()));
    }

    public function testItemsReadObjectsAndSkipEmptyEntries(): void
    {
        $object = new class {
            public string $id = 'open';

            public function label(): string
            {
                return 'Open';
            }
        };
        $menu = new MenuButton('...', [$object, [], 'text', ['label' => 'Only a label']]);

        $items = $menu->menuItems();

        $this->assertCount(2, $items);
        $this->assertSame(['open', 'Open', $object], [$items[0]->id, $items[0]->label, $items[0]->source]);
        $this->assertSame('Only a label', $items[1]->id);
    }
}

final class MenuTestDelete extends Command
{
    public function __construct(public readonly int $id) {}

    public static function type(): string
    {
        return 'test.menu_delete';
    }
}
