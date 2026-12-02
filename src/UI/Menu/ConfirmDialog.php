<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/** Ready-made confirmation screen: title, text, a confirm and a cancel row. */
final class ConfirmDialog
{
    private function __construct() {}

    /**
     * Build the dialog and push it. Confirm and cancel both close it first, then run their callback
     * (which may push a follow-up screen). Back/Escape counts as cancel.
     *
     * @param (\Closure(): void)|null $onConfirm
     * @param (\Closure(): void)|null $onCancel
     * @param bool $cancelFirst select Cancel on open - the safe default for destructive confirmations
     * @param (\Closure(string): string)|null $translate resolves locale keys in title, body and both button texts
     */
    public static function push(
        MenuStack $stack,
        string $title,
        string $body,
        string $confirmLabel,
        string $cancelLabel,
        ?\Closure $onConfirm = null,
        ?\Closure $onCancel = null,
        bool $cancelFirst = true,
        ?\Closure $translate = null,
    ): Menu {
        $dialog = null;
        $close = static function () use ($stack, &$dialog): void {
            if ($stack->top() === $dialog) {
                $stack->pop();
            }
        };
        $dialog = new Menu(
            'confirm',
            [
                MenuItem::action('confirm', $confirmLabel, static function () use ($close, $onConfirm): void {
                    $close();
                    if ($onConfirm !== null) {
                        $onConfirm();
                    }
                }),
                MenuItem::action('cancel', $cancelLabel, static function () use ($close, $onCancel): void {
                    $close();
                    if ($onCancel !== null) {
                        $onCancel();
                    }
                }),
            ],
            $title,
            $body,
            // The stack pops on Back itself; only the callback is ours.
            static function () use ($onCancel): void {
                if ($onCancel !== null) {
                    $onCancel();
                }
            },
            $translate,
        );
        $dialog->placement = MenuPlacement::Center;
        $dialog->dimBackground = true;
        if ($cancelFirst) {
            $dialog->select('cancel');
        }
        $stack->push($dialog);

        return $dialog;
    }
}
