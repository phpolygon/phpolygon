<?php

declare(strict_types=1);

namespace PHPolygon\Staging\Grid;

use InvalidArgumentException;

/**
 * The replay of a list of grid moves as timed segments: what a machine that drives a recorded run needs, whatever it looks
 * like. Immutable; {@see pose()} is a pure function of the time.
 *
 * The moves start after `$lead` seconds and follow each other; a run longer than `$maxRun` seconds is played faster so that it
 * never takes longer; `$tail` seconds rest at the end. A move lasts its own `$seconds`, else what `$actionSeconds` says for its
 * tag, else `$turnSeconds` when it turns, else `$stepSeconds` when it drives; a move that does none of that is left out.
 * What the moves mean (walls, goals, what stops a drive) is the game's business; the engine replays the result.
 */
final readonly class GridTimeline
{
    /** @var list<GridMove> the moves that take time, in order */
    public array $moves;

    /** @var list<float> second each move starts */
    private array $starts;

    /** @var list<float> played seconds of each move */
    private array $lengths;

    public float $duration;

    public int $startX;

    public int $startZ;

    /**
     * @param list<GridMove>        $moves
     * @param array<string, float>  $actionSeconds action tag => seconds
     * @param int|null              $startX        start cell; default the first move's, needed when the list may be empty
     */
    public function __construct(
        array $moves,
        float $lead = 0.5,
        float $maxRun = 10.0,
        float $tail = 0.6,
        float $stepSeconds = 0.55,
        float $turnSeconds = 0.35,
        array $actionSeconds = [],
        ?int $startX = null,
        ?int $startZ = null,
    ) {
        if ($lead < 0.0 || $maxRun <= 0.0 || $tail < 0.0) {
            throw new InvalidArgumentException('GridTimeline: lead and tail must not be negative, the longest run positive.');
        }
        $this->startX = $startX ?? ($moves[0]->fromX ?? 0);
        $this->startZ = $startZ ?? ($moves[0]->fromZ ?? 0);
        $kept = [];
        $lengths = [];
        foreach ($moves as $move) {
            $seconds = $move->seconds ?? $actionSeconds[$move->action]
                ?? ($move->turns() ? $turnSeconds : ($move->drives() ? $stepSeconds : 0.0));
            if ($seconds > 0.0) {
                $kept[] = $move;
                $lengths[] = $seconds;
            }
        }
        $total = array_sum($lengths);
        $scale = $total > $maxRun ? $maxRun / $total : 1.0;
        $clock = $lead;
        $starts = [];
        foreach ($lengths as $i => $seconds) {
            $starts[] = $clock;
            $lengths[$i] = $seconds * $scale;
            $clock += $lengths[$i];
        }
        $this->moves = $kept;
        $this->starts = $starts;
        $this->lengths = $lengths;
        $this->duration = $clock + $tail;
    }

    /**
     * Moves from a list of states, the first of them the start: a cell and a heading (0 north = -z, 1 east = +x, 2 south,
     * 3 west, clockwise seen from above) after each action. A turn is the short way round, a half turn goes right.
     *
     * @param list<array{0: int, 1: int, 2: int, 3?: string}> $states x, z, heading, action that led here
     * @return list<GridMove>
     */
    public static function movesFromStates(array $states): array
    {
        $moves = [];
        $yaw = 0.0;
        for ($i = 1, $n = count($states); $i < $n; $i++) {
            [$x, $z, $heading] = $states[$i];
            $clockwise = (($heading - $states[$i - 1][2]) % 4 + 4) % 4;
            $turn = match ($clockwise) {
                1 => -M_PI_2,
                2 => -M_PI,
                3 => M_PI_2,
                default => 0.0,
            };
            $moves[] = new GridMove($states[$i - 1][0], $states[$i - 1][1], $x, $z, $yaw, $yaw + $turn, $states[$i][3] ?? '');
            $yaw += $turn;
        }

        return $moves;
    }

    /**
     * @param list<array{0: int, 1: int, 2: int, 3?: string}> $states see {@see movesFromStates()}
     * @param array<string, float>                            $actionSeconds
     */
    public static function fromStates(
        array $states,
        float $lead = 0.5,
        float $maxRun = 10.0,
        float $tail = 0.6,
        float $stepSeconds = 0.55,
        float $turnSeconds = 0.35,
        array $actionSeconds = [],
    ): self {
        if ($states === []) {
            throw new InvalidArgumentException('GridTimeline: the start state is missing.');
        }

        return new self(self::movesFromStates($states), $lead, $maxRun, $tail, $stepSeconds, $turnSeconds, $actionSeconds, $states[0][0], $states[0][1]);
    }

    /** Second the move at $index starts. */
    public function startOf(int $index): float
    {
        return $this->starts[$index];
    }

    /** Played seconds of the move at $index. */
    public function lengthOf(int $index): float
    {
        return $this->lengths[$index];
    }

    public function pose(float $time): GridPose
    {
        $pose = new GridPose($this->startX, $this->startZ, 0.0);
        foreach ($this->moves as $i => $move) {
            if ($time < $this->starts[$i]) {
                break;
            }
            $u = min(1.0, ($time - $this->starts[$i]) / $this->lengths[$i]);
            $pose = new GridPose(
                $move->fromX + ($move->toX - $move->fromX) * $u,
                $move->fromZ + ($move->toZ - $move->fromZ) * $u,
                $move->yawFrom + ($move->yawTo - $move->yawFrom) * $u,
                $move->action,
                $u,
                $i,
            );
        }

        return $pose;
    }

    public function finalPose(): GridPose
    {
        return $this->pose($this->duration);
    }
}
