<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Locale\LocaleManager;
use PHPolygon\UI\Menu\ConfirmDialog;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuCommand;
use PHPolygon\UI\Menu\MenuEvent;
use PHPolygon\UI\Menu\MenuEventKind;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuStack;
use PHPUnit\Framework\TestCase;

final class MenuTest extends TestCase
{
    private function selectedId(?Menu $m): ?string
    {
        return $m?->selectedItem()?->id;
    }

    private function valueOf(Menu $m, string $id): bool|string|null
    {
        return $m->item($id)?->value;
    }

    private function menu(): Menu
    {
        return new Menu('main', [
            MenuItem::action('a', 'A'),
            MenuItem::action('b', 'B', enabled: false),
            MenuItem::action('c', 'C'),
        ]);
    }

    public function testStartsOnFirstEnabledItem(): void
    {
        $menu = new Menu('m', [MenuItem::action('x', 'X', enabled: false), MenuItem::action('y', 'Y')]);
        self::assertSame(1, $menu->selectedIndex());
    }

    public function testSelectionSkipsDisabledAndWraps(): void
    {
        $menu = $this->menu();
        $menu->moveSelection(1);
        self::assertSame('c', $this->selectedId($menu));
        $menu->moveSelection(1);
        self::assertSame('a', $this->selectedId($menu));
        $menu->moveSelection(-1);
        self::assertSame('c', $this->selectedId($menu));
    }

    public function testAllDisabledHasNoSelectionAndIgnoresInput(): void
    {
        $menu = new Menu('m', [MenuItem::action('x', 'X', enabled: false)]);
        $menu->moveSelection(1);
        self::assertSame(-1, $menu->selectedIndex());
        self::assertNull($menu->activate());
    }

    public function testDisablingTheSelectedItemMovesSelection(): void
    {
        $menu = $this->menu();
        $menu->setEnabled('a', false);
        self::assertSame('c', $this->selectedId($menu));
        self::assertFalse($menu->select('a'));
        self::assertFalse($menu->selectIndex(1));
    }

    public function testActivateFiresCallbackAndReturnsEvent(): void
    {
        $seen = [];
        $menu = new Menu('m', [MenuItem::action('go', 'Go', function (MenuEvent $e) use (&$seen): void {
            $seen[] = $e->itemId;
        })]);
        $event = $menu->activate();
        self::assertSame(MenuEventKind::Activate, $event?->kind);
        self::assertSame(['go'], $seen);
    }

    public function testToggleFlipsOnActivateAndSetsWithArrows(): void
    {
        $values = [];
        $menu = new Menu('m', [MenuItem::toggle('t', 'T', false, function (MenuEvent $e) use (&$values): void {
            $values[] = $e->value;
        })]);
        $menu->activate();
        self::assertTrue($this->valueOf($menu, 't'));
        self::assertNull($menu->adjust(1), 'already on');
        $menu->adjust(-1);
        self::assertSame([true, false], $values);
    }

    public function testActivateFlipsAToggleBothWays(): void
    {
        $values = [];
        $menu = new Menu('m', [MenuItem::toggle('t', 'T', true, function (MenuEvent $e) use (&$values): void {
            $values[] = $e->value;
        })]);
        $menu->activate();
        $menu->activate();
        $menu->activate();
        self::assertSame([false, true, false], $values);
    }

    public function testChoiceCyclesBothWaysAndWraps(): void
    {
        $menu = new Menu('m', [MenuItem::choice('c', 'C', ['x', 'y', 'z'], 'z')]);
        $menu->adjust(1);
        self::assertSame('x', $this->valueOf($menu, 'c'));
        $menu->adjust(-1);
        self::assertSame('z', $this->valueOf($menu, 'c'));
        $event = $menu->activate();
        self::assertSame(MenuEventKind::Change, $event?->kind);
        self::assertSame('x', $event->value);
    }

    public function testChoiceNeedsOptions(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MenuItem::choice('c', 'C', [], '');
    }

    public function testLocaleChoiceListsLoadedLocalesAndSetsTheLocale(): void
    {
        $locales = new LocaleManager('en');
        $locales->add('en', ['k' => 'v']);
        $locales->add('de', ['k' => 'w']);
        $item = MenuItem::localeChoice('lang', 'Language', $locales, ['de' => 'Deutsch']);
        self::assertSame(['en', 'de'], $item->options);
        $menu = new Menu('m', [$item]);
        $menu->adjust(1);
        self::assertSame('de', $locales->getLocale());
        self::assertSame('Deutsch', $item->valueText());
    }

    private function translator(): LocaleManager
    {
        $locales = new LocaleManager('de');
        $locales->add('de', [
            'menu.start' => 'Starten',
            'menu.sound' => 'Ton',
            'menu.size' => 'Größe',
            'size.small' => 'Klein',
            'state.on' => 'An',
            'dialog.yes' => 'Ja',
            'dialog.no' => 'Nein',
            'dialog.title' => 'Beenden?',
            'low' => 'must not replace a raw option value',
        ]);

        return $locales;
    }

    public function testEveryRowAndOptionTextMayBeALocaleKey(): void
    {
        $menu = new Menu('m', [
            MenuItem::actionKey('a', 'menu.start'),
            MenuItem::action('l', 'Literal'),
            MenuItem::toggle('t', 'menu.sound', true),
            MenuItem::choice('c', 'menu.size', ['s', 'low'], 's', optionLabels: ['s' => 'size.small']),
        ], translate: fn(string $k): string => $this->translator()->t($k));
        $menu->onLabel = 'state.on';
        [$action, $literal, $toggle, $choice] = $menu->items();

        self::assertSame('Starten', $menu->labelOf($action));
        self::assertSame('Literal', $menu->labelOf($literal));
        self::assertSame('Ton', $menu->labelOf($toggle));
        self::assertSame('An', $menu->valueTextOf($toggle));
        self::assertSame('Größe', $menu->labelOf($choice));
        self::assertSame('Klein', $menu->valueTextOf($choice));
        $choice->adjust(1);
        self::assertSame('low', $menu->valueTextOf($choice));
    }

    public function testConfirmDialogTranslatesTitleAndButtons(): void
    {
        $dialog = ConfirmDialog::push(
            new MenuStack(),
            'dialog.title',
            '',
            'dialog.yes',
            'dialog.no',
            translate: fn(string $k): string => $this->translator()->t($k),
        );
        [$yes, $no] = $dialog->items();

        self::assertSame('Beenden?', $dialog->text($dialog->title));
        self::assertSame('Ja', $dialog->labelOf($yes));
        self::assertSame('Nein', $dialog->labelOf($no));
    }

    public function testStackPushPopReplaceAndTopReceivesCommands(): void
    {
        $stack = new MenuStack();
        $root = $this->menu();
        $child = $this->menu();
        $stack->push($root);
        $stack->push($child);
        self::assertSame(2, $stack->count());
        $stack->handle(MenuCommand::Down);
        self::assertSame(2, $child->selectedIndex());
        self::assertSame(0, $root->selectedIndex());
        $other = $this->menu();
        $stack->replace($other);
        self::assertSame($other, $stack->top());
        self::assertSame(2, $stack->count());
        self::assertSame($other, $stack->pop());
        self::assertSame($root, $stack->top());
    }

    public function testBackPopsAboveRootButNotTheRoot(): void
    {
        $backs = 0;
        $stack = new MenuStack();
        $stack->push(new Menu('root', [MenuItem::action('a', 'A')], onBack: function () use (&$backs): void {
            $backs++;
        }));
        $stack->push(new Menu('child', [MenuItem::action('a', 'A')]));
        $stack->handle(MenuCommand::Back);
        self::assertSame(1, $stack->count());
        self::assertSame(0, $backs);
        $event = $stack->handle(MenuCommand::Back);
        self::assertSame(1, $stack->count(), 'root stays');
        self::assertSame(1, $backs);
        self::assertSame(MenuEventKind::Back, $event?->kind);
    }

    public function testBackCallbackThatPopsItselfIsNotPoppedTwice(): void
    {
        $stack = new MenuStack();
        $stack->push(new Menu('root', [MenuItem::action('a', 'A')]));
        $stack->push(new Menu('mid', [MenuItem::action('a', 'A')]));
        $stack->push(new Menu('top', [MenuItem::action('a', 'A')], onBack: function () use ($stack): void {
            $stack->pop();
        }));
        $stack->back();
        self::assertSame('mid', $stack->top()?->id);
    }

    public function testConfirmDialogConfirmCancelAndBack(): void
    {
        $log = [];
        $stack = new MenuStack();
        $stack->push($this->menu());

        $dialog = ConfirmDialog::push($stack, 'Quit?', 'Unsaved.', 'Quit', 'Stay', function () use (&$log): void {
            $log[] = 'confirm';
        }, function () use (&$log): void {
            $log[] = 'cancel';
        });
        self::assertSame('cancel', $this->selectedId($dialog), 'safe default');
        self::assertSame(2, $stack->count());

        $stack->handle(MenuCommand::Up);
        self::assertSame('confirm', $this->selectedId($dialog));
        $stack->handle(MenuCommand::Confirm);
        self::assertSame(['confirm'], $log);
        self::assertSame(1, $stack->count());

        ConfirmDialog::push($stack, 'Quit?', '', 'Quit', 'Stay', null, function () use (&$log): void {
            $log[] = 'cancel';
        });
        $stack->handle(MenuCommand::Back);
        self::assertSame(['confirm', 'cancel'], $log);
        self::assertSame(1, $stack->count());

        ConfirmDialog::push($stack, 'Quit?', '', 'Quit', 'Stay', null, function () use (&$log): void {
            $log[] = 'cancel2';
        }, cancelFirst: false);
        self::assertSame('confirm', $this->selectedId($stack->top()));
        $stack->handle(MenuCommand::Down);
        $stack->handle(MenuCommand::Confirm);
        self::assertSame(['confirm', 'cancel', 'cancel2'], $log);
        self::assertSame(1, $stack->count());
    }
}
