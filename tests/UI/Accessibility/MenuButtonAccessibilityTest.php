<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Accessibility;

use PHPUnit\Framework\TestCase;
use PHPolygon\Testing\RecordingAccessibilitySink;
use PHPolygon\Testing\ScriptedInput;
use PHPolygon\Tests\UI\Widget\WidgetTestHelper;
use PHPolygon\UI\Accessibility\AccessibilityBridge;
use PHPolygon\UI\UIStyle;
use PHPolygon\UI\Widget\MenuButton;
use PHPolygon\UI\Widget\MenuButtonItem;
use PHPolygon\UI\Widget\VBox;
use PHPolygon\UI\Widget\WidgetTree;

/** The overflow menu as assistive technology sees and operates it. */
class MenuButtonAccessibilityTest extends TestCase
{
    private RecordingAccessibilitySink $sink;
    private AccessibilityBridge $bridge;
    private WidgetTree $tree;
    private MenuButton $menu;

    /** @var list<string> */
    private array $picked = [];

    protected function setUp(): void
    {
        $this->picked = [];
        $this->menu = new MenuButton('...', [
            ['id' => 'rename', 'label' => 'Rename'],
            ['id' => 'delete', 'label' => 'Delete', 'enabled' => false],
        ]);
        $this->menu->accessibleLabel = 'Card actions';
        $this->menu->accessibleId = 'actions';
        $this->menu->on('click', function (MenuButtonItem $item): void {
            $this->picked[] = $item->id;
        });
        $root = new VBox();
        $root->addChild($this->menu);
        $this->tree = new WidgetTree($root, new WidgetTestHelper(), new ScriptedInput(), 800, 600, UIStyle::dark());
        $this->tree->performLayout();
        $this->sink = new RecordingAccessibilitySink();
        $this->bridge = new AccessibilityBridge($this->sink, 'Window');
    }

    private function sync(): void
    {
        $this->assertTrue($this->bridge->sync($this->tree), (string) $this->bridge->getLastError());
    }

    public function testClosedMenuIsANamedExpandableButton(): void
    {
        $this->sync();

        $node = $this->sink->tree['id:actions'];
        $this->assertSame('button', $node['role']);
        $this->assertSame('Card actions', $node['label']);
        $this->assertSame(['click', 'focus', 'expand'], $node['actions']);
        $this->assertArrayNotHasKey('children', $node);
    }

    public function testWithoutAnExplicitNameTheTooltipBeatsTheEllipsis(): void
    {
        $this->menu->accessibleLabel = '';
        $this->menu->tooltip = 'More actions';

        $this->sync();

        $this->assertSame('More actions', $this->sink->tree['id:actions']['label']);
    }

    public function testExpandShowsMenuItemsAndClickPicksOne(): void
    {
        $this->sync();
        $this->sink->request('id:actions', 'expand');
        $this->sync();

        $this->assertTrue($this->menu->open);
        $this->assertSame(['id:actions/menu'], $this->sink->tree['id:actions']['children']);
        $this->assertSame('menu', $this->sink->tree['id:actions/menu']['role']);
        $first = $this->sink->tree['id:actions/menu/0'];
        $this->assertSame(['menu_item', 'Rename'], [$first['role'], $first['label']]);
        $this->assertTrue($this->sink->tree['id:actions/menu/1']['disabled']);

        $this->sink->request('id:actions/menu/1', 'click');
        $this->sync();
        $this->assertSame([], $this->picked, 'a disabled item is not picked');
        $this->assertTrue($this->menu->open);

        $this->sink->request('id:actions/menu/0', 'click');
        $this->sync();
        $this->assertSame(['rename'], $this->picked);
        $this->assertFalse($this->menu->open);
        $this->assertSame([], $this->sink->tree['id:actions']['children'] ?? []);
    }

    public function testKeyboardCursorMovesTheReportedFocusOntoTheItem(): void
    {
        $this->tree->setKeyboardNavigation(true);
        $this->tree->setFocus($this->menu, true);
        $this->tree->activate($this->menu);

        $this->sync();

        $this->assertSame('id:actions/menu/0', $this->sink->focus);
    }
}
