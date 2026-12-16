<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * A sign that shows how far something has come: up to {@see MAX_LINES} lines of text (what is being built, what material
 * is missing, how it gets there: the meaning of a slot is the game's) and a progress bar. Driven by
 * {@see \PHPolygon\System\ProgressBoardSystem}, built by {@see \PHPolygon\Prefab\ProgressBoardPrefab}.
 *
 * A line is either a translation key with named parameters, which the game's resolver turns into a plain string
 * (the engine looks nothing up), or a ready string. The board knows no language and no game: set lines and progress
 * when the state changes, call {@see activate()} when the player uses it, and bind that to a dialogue.
 */
#[Serializable]
#[Category('UI')]
class ProgressBoard extends AbstractComponent
{
    public const int MAX_LINES = 3;

    /**
     * Slot => ['key' => string, 'params' => array, 'text' => string]; a ready text wins over a key.
     *
     * @var list<array{key: string, params: array<string, mixed>, text: string}>
     */
    #[Property]
    public array $lines = [];

    /** 0..1, how far it has come. */
    #[Property]
    public float $progress = 0.0;

    /** Length of the bar's track in the board's own units (metres at scale 1); the prefab sets it. */
    #[Property]
    public float $trackWidth = 0.0;

    /** Bumped by every change, so the system redraws only what changed. */
    #[Hidden]
    public int $revision = 1;

    /** Uses by the player since the system last reported them. */
    #[Hidden]
    public int $pendingActivations = 0;

    /** What the system has drawn: revision and the resolver's own stamp. */
    #[Hidden]
    public int $drawnRevision = 0;

    #[Hidden]
    public int $drawnStamp = -1;

    /** Parts, found by name suffix `_Text` and `_Fill` under the board the first time they are needed. */
    #[Hidden]
    public ?int $textEntityId = null;

    #[Hidden]
    public ?int $fillEntityId = null;

    #[Hidden]
    public bool $partsSearched = false;

    /**
     * Slot 0..2 shows the translation key $key with $params (resolved by the game's resolver).
     *
     * @param array<string, mixed> $params
     */
    public function setLine(int $slot, string $key, array $params = []): void
    {
        $this->put($slot, ['key' => $key, 'params' => $params, 'text' => '']);
    }

    /** Slot 0..2 shows a ready string. */
    public function setText(int $slot, string $text): void
    {
        $this->put($slot, ['key' => '', 'params' => [], 'text' => $text]);
    }

    public function clearLine(int $slot): void
    {
        $this->put($slot, ['key' => '', 'params' => [], 'text' => '']);
    }

    public function setProgress(float $progress): void
    {
        $progress = max(0.0, min(1.0, $progress));
        if ($progress !== $this->progress) {
            $this->progress = $progress;
            $this->revision++;
        }
    }

    /** The player used the board: the system reports it once (event and {@see \PHPolygon\System\ProgressBoardSystem::takeActivated()}). */
    public function activate(): void
    {
        $this->pendingActivations++;
    }

    /** Draw again, e.g. after the language changed. */
    public function touch(): void
    {
        $this->revision++;
    }

    /** @param array{key: string, params: array<string, mixed>, text: string} $line */
    private function put(int $slot, array $line): void
    {
        if ($slot < 0 || $slot >= self::MAX_LINES) {
            throw new \InvalidArgumentException('A progress board has slots 0..' . (self::MAX_LINES - 1));
        }
        $empty = ['key' => '', 'params' => [], 'text' => ''];
        for ($i = count($this->lines); $i <= $slot; $i++) {
            $this->lines[$i] = $empty;
        }
        if ($this->lines[$slot] !== $line) {
            $this->lines[$slot] = $line;
            $this->revision++;
        }
    }
}
