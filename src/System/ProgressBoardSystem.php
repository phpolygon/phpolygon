<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\NameTag;
use PHPolygon\Component\ProgressBoard;
use PHPolygon\Component\SurfaceText;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\ProgressBoardActivated;
use PHPolygon\Math\Vec3;

/**
 * Keeps every {@see ProgressBoard} on what it should show: the lines go to the `_Text` surface of the board, the progress to
 * the width of its `_Fill` bar, and a use of the board is reported once.
 *
 * The engine knows no language. The game gives a resolver that turns a translation key and its named parameters into a
 * string; a board that holds ready strings needs none of it. A board is redrawn only when it changed, or when `$stamp`
 * (a number that changes with the language, e.g. a counter the game bumps on a language change) did.
 *
 * Register it in the update phase before the system that bakes surface texts.
 */
class ProgressBoardSystem extends AbstractSystem
{
    /** @var list<int> */
    private array $activated = [];

    /**
     * @param \Closure(string, array<string, mixed>): string $resolve key and parameters to the text to show
     * @param (\Closure(): int)|null $stamp changes whenever the resolver would answer differently (language)
     */
    public function __construct(
        private readonly \Closure $resolve,
        private readonly ?EventDispatcher $events = null,
        private readonly ?\Closure $stamp = null,
    ) {}

    public function update(World $world, float $dt): void
    {
        $stamp = $this->stamp === null ? 0 : ($this->stamp)();
        $ids = array_keys($world->componentPool(ProgressBoard::class));
        sort($ids);
        foreach ($ids as $id) {
            $board = $world->tryGetComponent($id, ProgressBoard::class);
            if (!$board instanceof ProgressBoard) {
                continue;
            }
            if ($board->drawnRevision !== $board->revision || $board->drawnStamp !== $stamp) {
                $this->draw($world, $id, $board);
                $board->drawnRevision = $board->revision;
                $board->drawnStamp = $stamp;
            }
            if ($board->pendingActivations > 0) {
                $count = $board->pendingActivations;
                $board->pendingActivations = 0;
                $lines = $this->linesOf($world, $id);
                for ($i = 0; $i < $count; $i++) {
                    $this->activated[] = $id;
                    $this->events?->dispatch(new ProgressBoardActivated($id, $board->progress, $lines));
                }
            }
        }
    }

    /**
     * The board's lines as plain strings, empty slots left out: what a dialogue takes.
     *
     * @return list<string>
     */
    public function linesOf(World $world, int $id): array
    {
        $board = $world->tryGetComponent($id, ProgressBoard::class);
        if (!$board instanceof ProgressBoard) {
            return [];
        }
        $out = [];
        foreach ($board->lines as $line) {
            $text = $line['text'] !== '' ? $line['text'] : ($line['key'] !== '' ? ($this->resolve)($line['key'], $line['params']) : '');
            if ($text !== '') {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * Boards used since the last call, one entry per use, in order.
     *
     * @return list<int>
     */
    public function takeActivated(): array
    {
        $out = $this->activated;
        $this->activated = [];

        return $out;
    }

    private function draw(World $world, int $id, ProgressBoard $board): void
    {
        if (!$board->partsSearched) {
            $this->findParts($world, $id, $board);
        }
        if ($board->textEntityId !== null && $world->isAlive($board->textEntityId)) {
            $text = $world->tryGetComponent($board->textEntityId, SurfaceText::class);
            if ($text instanceof SurfaceText) {
                $joined = implode("\n", $this->linesOf($world, $id));
                if ($text->text !== $joined || $text->textKey !== '') {
                    $text->setText($joined);
                }
            }
        }
        if ($board->fillEntityId !== null && $world->isAlive($board->fillEntityId)) {
            $this->drawFill($world, $board->fillEntityId, $board);
        }
    }

    private function drawFill(World $world, int $fillId, ProgressBoard $board): void
    {
        $transform = $world->tryGetComponent($fillId, Transform3D::class);
        if (!$transform instanceof Transform3D || $board->trackWidth <= 0.0) {
            return;
        }
        $width = $board->trackWidth * $board->progress;
        // Grows from the track's left end (local -X) to the right.
        $transform->position = new Vec3(-$board->trackWidth / 2.0 + $width / 2.0, $transform->position->y, $transform->position->z);
        $transform->scale = new Vec3(max($width, 1.0e-4), $transform->scale->y, $transform->scale->z);
        $mesh = $world->tryGetComponent($fillId, MeshRenderer::class);
        if ($mesh instanceof MeshRenderer) {
            $mesh->visible = $board->progress > 0.0;
        }
    }

    private function findParts(World $world, int $id, ProgressBoard $board): void
    {
        $board->partsSearched = true;
        $root = $world->tryGetComponent($id, Transform3D::class);
        if (!$root instanceof Transform3D) {
            return;
        }
        foreach ($root->childEntityIds as $childId) {
            $tag = $world->tryGetComponent($childId, NameTag::class);
            if (!$tag instanceof NameTag) {
                continue;
            }
            if (str_ends_with($tag->name, '_Text')) {
                $board->textEntityId ??= $childId;
            } elseif (str_ends_with($tag->name, '_Fill')) {
                $board->fillEntityId ??= $childId;
            }
        }
    }
}
