<?php

declare(strict_types=1);

namespace PHPolygon\Staging;

use PHPolygon\Component\StagedMover;
use PHPolygon\Component\StagedPart;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Extension point of {@see \PHPolygon\System\StagedSceneSystem} for what data cannot say: a game
 * that computes a pose or a visibility itself, e.g. a machine that replays a program the player
 * wrote. Parts and movers name their driver in `$driver`; the game registers it under that id.
 * Every method may answer null, which means "as declared on the component".
 *
 * Driven parts and movers are asked every update, in every phase, so an answer may change while the
 * progress does not (a new program under a settled key). A driver caches what is expensive and
 * writes nothing: the system stays the only writer.
 */
abstract class StagedDriver
{
    /**
     * Called after the system (re)built its index, with the awake entities that name this driver,
     * keyed by entity id: for what needs the whole group, such as a common pivot.
     *
     * @param array<int, StagedPart> $parts
     * @param array<int, StagedMover> $movers
     */
    public function bind(array $parts, array $movers): void
    {
    }

    /**
     * Whether $key keeps moving once settled: its parts and movers are then asked with
     * {@see StagedPhase::Running} and a clock that starts at zero when the key settles, stands still while
     * the game is paused or the player is beyond the system's far distance, and starts anew after lost or
     * restored progress. Under reduced motion the key stays Settled.
     */
    public function runs(string $key): bool
    {
        return false;
    }

    /** Seconds the demonstration of $key lasts; null = as declared. */
    public function duration(string $key): ?float
    {
        return null;
    }

    /** Seconds a quiet repeat of $key lasts; null = as long as {@see duration()}, or as declared. */
    public function repeatDuration(string $key): ?float
    {
        return $this->duration($key);
    }

    /**
     * Whether a part is shown. $phase is the phase of the part's own key (never Repeating: parts
     * stay settled during a repeat), $time the demonstration's or the running clock (0 outside both).
     */
    public function shown(int $entityId, StagedPart $part, StagedPhase $phase, float $time): ?bool
    {
        return null;
    }

    /**
     * The local pose of a mover. $rest and $restRotation are its resolved rest pose. A mover that
     * does not repeat is asked with Settled while its key repeats.
     */
    public function pose(
        int $entityId,
        StagedMover $mover,
        Vec3 $rest,
        Quaternion $restRotation,
        StagedPhase $phase,
        float $time,
    ): ?StagedPose {
        return null;
    }
}
