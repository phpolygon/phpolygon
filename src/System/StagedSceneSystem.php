<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\MeshCollider3D;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\StagedDemonstration;
use PHPolygon\Component\StagedMover;
use PHPolygon\Component\StagedPart;
use PHPolygon\Component\StagedSignal;
use PHPolygon\Component\Signals;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\ComponentInterface;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\SceneLoaded;
use PHPolygon\Event\StagedDemonstrationFinished;
use PHPolygon\Event\StagedDemonstrationStarted;
use PHPolygon\Event\StagedProgressReverted;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Motion\MotionTime;
use PHPolygon\Motion\SignalSource;
use PHPolygon\Staging\StagedDriver;
use PHPolygon\Staging\StagedMoverRef;
use PHPolygon\Staging\StagedPartRef;
use PHPolygon\Staging\StagedPhase;

/**
 * Parts of a scene change as the game progresses, and a short demonstration plays when the progress
 * was just made. SOLE WRITER of `MeshRenderer::$visible` and the collider activation (`isTrigger`)
 * of every {@see StagedPart} entity and of the local transform of every {@see StagedMover}.
 *
 * Everything is derived from the game's progress: opaque string keys, asked through `$progress`.
 * A key counts in three ways:
 *  - not reached: the authored rest state;
 *  - demonstrating: reached during play ({@see completed()}), shown by its demonstration; parts of
 *    the key already count it, {@see StagedPart::$late} parts do not yet;
 *  - settled: the end state. Reached keys that arrive any other way (scene load, game load, a
 *    developer's jump, an area that appears) are settled at once and silently; a repeated
 *    completion changes nothing.
 * A completion that waits for its demonstration keeps the rest state. Demonstrations play one at a
 * time; they wait while `$hold` answers true (an editor is open) and stand still while `$paused`
 * does. A player further than {@see $farDistance} from the key's anchor gets the end state at once,
 * also in the middle of a demonstration; so does a player who asked for reduced motion, who also
 * gets no repeats. Progress that goes back is reverted.
 *
 * A part with a switched collider never flips while the player stands on it or inside it, and the
 * parts of one group flip together or not at all. The first apply of a part, a {@see restore()}d
 * state and progress found without a completion skip that guard: the player's position then belongs
 * to the new state ({@see $releaseAllOnSilentChange} sets how far the last one reaches).
 *
 * Now and then the {@see StagedMover::$repeats} movers of one settled key near the player replay
 * quietly, one key at a time.
 *
 * What keeps moving after the repair: a {@see StagedSignal} switches a signal channel on from the
 * start of the demonstration (SOLE WRITER of that channel), and a driver that {@see StagedDriver::runs()}
 * a key gets a running clock for it.
 *
 * The world is searched only when staged components, their renderers, colliders or transforms were
 * attached or detached, or an entity went dormant or woke. Parts are written only while something
 * can change (state changes, a demonstration, a blocked flip, a driver); after editing a component
 * at run time call {@see invalidate()}.
 *
 * Reads no input. Register it after whatever records the progress, BEFORE Transform3DSystem and
 * the physics.
 */
class StagedSceneSystem extends AbstractSystem
{
    /** A player further from a key's anchor than this (m, measured in the XZ plane) gets the end state at once. */
    public float $farDistance = 40.0;
    /** The quiet repeat: at most every so often (s), one key at a time, and only with the player this close (m). */
    public float $repeatInterval = 20.0;
    public float $repeatDistance = 25.0;
    /** Seconds a derived demonstration stays after the last time its parts declare. */
    public float $tailSeconds = 0.5;
    /** How far beside and below a collider the player still counts as being on it (m). */
    public float $standingMargin = 0.1;
    /** How far above a collider's top the player's feet still count as being on it (m). */
    public float $standingReach = 1.8;
    /**
     * Off: progress found without a completion, or taken back, releases only the parts that use that
     * key from the standing guard. On: it releases every held flip of the world, for a game in which
     * any such change means the player belongs to the new state everywhere.
     */
    public bool $releaseAllOnSilentChange = false;

    private readonly \Closure $progress;
    private readonly \Closure $player;
    private readonly \Closure $hold;
    private readonly \Closure $paused;
    private readonly \Closure $reducedMotion;
    private readonly ?\Closure $available;

    /** @var array<string, StagedDriver> */
    private array $drivers = [];

    // ─── Index ────────────────────────────────────────────────────────────

    /** @var \WeakMap<World, bool> worlds whose attach/detach this system observes */
    private \WeakMap $observed;
    /** @var \WeakReference<World>|null the world the index was built from */
    private ?\WeakReference $indexed = null;
    private bool $stale = true;
    private int $dormancy = -1;
    /** @var list<array<int, ComponentInterface>> the staged component pools the index was built from */
    private array $pools = [];
    /** @var list<StagedPartRef> */
    private array $parts = [];
    /** @var array<string, list<StagedPartRef>> */
    private array $groups = [];
    /** @var list<StagedPartRef> parts a driver may decide */
    private array $drivenParts = [];
    /** @var array<string, list<StagedPartRef>> parts with a window on the demonstration of a key */
    private array $timedParts = [];
    /** @var list<StagedMoverRef> */
    private array $movers = [];
    /** @var list<array{int, StagedSignal}> entity id and component */
    private array $signals = [];
    /** @var list<string> keys with a driven part or mover: those that may keep running */
    private array $runKeys = [];
    /** @var array<string, StagedDemonstration> */
    private array $declared = [];
    /** @var list<string> every key the index refers to */
    private array $keys = [];
    /** @var list<string> keys with a repeating mover, in discovery order */
    private array $repeatKeys = [];
    /** @var array<string, array{float, float}|null> world XZ per key, computed on first use */
    private array $anchors = [];
    private bool $settledTransforms = false;
    /** @var \WeakMap<StagedPart, true> parts that were applied at least once */
    private \WeakMap $applied;

    // ─── Progress state ───────────────────────────────────────────────────

    /** @var array<string, true> keys shown in their end state */
    private array $settled = [];
    /** @var list<string> reached during play, waiting for the demonstration */
    private array $queue = [];
    private ?string $demoKey = null;
    private float $demoTime = 0.0;
    private float $demoDuration = 0.0;
    private ?string $repeatKey = null;
    private float $repeatTime = 0.0;
    private float $repeatLength = 0.0;
    private float $repeatClock = 0.0;
    private int $repeatTurn = 0;
    /** @var array<string, float> settled keys a driver keeps running => seconds they have been running */
    private array $runTimes = [];
    /** A state changed: every part and mover is evaluated in this update. */
    private bool $dirty = true;
    /** @var list<string> groups whose flip the player held back in the last apply */
    private array $held = [];
    /** The next apply ignores the standing guard for every part. */
    private bool $forced = true;
    /** @var array<string, true> keys whose parts ignore the standing guard in the next apply */
    private array $forcedKeys = [];
    /** @var list<object> events of this update, dispatched when the world is consistent */
    private array $pending = [];

    /**
     * @param \Closure(string): bool        $progress      whether the game has reached a key
     * @param (\Closure(World): ?int)|null  $player        the player's entity id; default: the first awake entity with a
     *                                                     CharacterController3D and a Transform3D (name it if other characters exist)
     * @param (\Closure(): bool)|null       $hold          demonstrations and repeats do not start (an editor is open)
     * @param (\Closure(): bool)|null       $paused        demonstrations stand still (menu, pause, loading)
     * @param (\Closure(): bool)|null       $reducedMotion end states without movement or repeats; default: the engine's setting
     * @param (\Closure(): bool)|null       $available     false while the progress cannot be read: nothing happens then
     * @param array<string, StagedDriver>   $drivers       driver id => driver
     */
    public function __construct(
        \Closure $progress,
        private readonly ?EventDispatcher $events = null,
        ?\Closure $player = null,
        ?\Closure $hold = null,
        ?\Closure $paused = null,
        ?\Closure $reducedMotion = null,
        ?\Closure $available = null,
        array $drivers = [],
    ) {
        $this->progress = $progress;
        $this->player = $player ?? self::firstCharacter(...);
        $this->hold = $hold ?? static fn (): bool => false;
        $this->paused = $paused ?? static fn (): bool => false;
        $this->reducedMotion = $reducedMotion ?? MotionTime::reduced(...);
        $this->available = $available;
        $this->drivers = $drivers;
        $this->observed = new \WeakMap();
        $this->applied = new \WeakMap();

        $this->events?->listen(SceneLoaded::class, function (): void {
            $this->restore();
            $this->stale = true;
        });
    }

    /**
     * The player has just reached $key: demonstrate it. The progress source must already answer true.
     * Ignored for a key that is settled, demonstrating or waiting.
     */
    public function completed(string $key): void
    {
        if ($key === '' || isset($this->settled[$key]) || $this->demoKey === $key || in_array($key, $this->queue, true)) {
            return;
        }
        $this->queue[] = $key;
    }

    /**
     * The progress was replaced as a whole (a saved game was loaded): waiting and running
     * demonstrations are dropped, and the next update shows the new state at once, also under the
     * player. A scene load does this by itself.
     */
    public function restore(): void
    {
        if ($this->demoKey !== null) {
            $this->pending[] = new StagedDemonstrationFinished($this->demoKey, true);
        }
        $this->settled = [];
        $this->queue = [];
        $this->demoKey = null;
        $this->repeatKey = null;
        $this->repeatClock = 0.0;
        $this->runTimes = [];
        $this->forced = true;
        $this->dirty = true;
        $this->dispatchPending();
    }

    public function setDriver(string $id, StagedDriver $driver): void
    {
        $this->drivers[$id] = $driver;
        $this->stale = true;
    }

    /** Rebuild the index and write every part again in the next update, e.g. after editing a staged component. */
    public function invalidate(): void
    {
        $this->stale = true;
    }

    /** The key being demonstrated, if any. */
    public function demonstrating(): ?string
    {
        return $this->demoKey;
    }

    /** The key whose movers are repeating, if any. */
    public function repeating(): ?string
    {
        return $this->repeatKey;
    }

    public function isSettled(string $key): bool
    {
        return isset($this->settled[$key]);
    }

    /** Seconds $key has been running ({@see StagedDriver::runs()}); null = it is not. */
    public function runningSeconds(string $key): ?float
    {
        return $this->runTimes[$key] ?? null;
    }

    public function onWorldClear(World $world): void
    {
        $this->restore();
        $this->dropIndex();
        $this->stale = true;
    }

    public function update(World $world, float $dt): void
    {
        $this->refresh($world);
        if ($this->parts === [] && $this->movers === [] && $this->signals === [] && $this->demoKey === null) {
            return;
        }
        if ($this->available !== null && !($this->available)()) {
            return;
        }

        $id = ($this->player)($world);
        $player = $id !== null ? $world->tryGetComponent($id, Transform3D::class) : null;
        $controller = $id !== null ? $world->tryGetComponent($id, CharacterController3D::class) : null;
        $position = $player === null ? null : self::positionOf($player);

        $this->follow();
        $paused = (bool) ($this->paused)();
        if (!$paused) {
            $this->advance($world, max(0.0, $dt), $position);
        }
        $this->advanceRunning($world, $paused ? 0.0 : max(0.0, $dt), $position);
        $this->applyParts($position, $controller);
        $this->applyMovers();
        $this->applySignals($world);
        $this->dirty = false;
        $this->settledTransforms = true;
        $this->dispatchPending();
    }

    // ─── Key states ───────────────────────────────────────────────────────

    /** Bring the key states in line with the progress: lost progress drops, progress without a completion settles silently. */
    private function follow(): void
    {
        foreach ($this->keys as $key) {
            $known = isset($this->settled[$key]) || $this->demoKey === $key;
            $queued = $this->queue !== [] && in_array($key, $this->queue, true);
            if (!($this->progress)($key)) {
                if ($known || $queued) {
                    unset($this->settled[$key], $this->runTimes[$key]);
                    if ($queued) {
                        $this->queue = array_values(array_diff($this->queue, [$key]));
                    }
                    if ($this->demoKey === $key) {
                        $this->demoKey = null;
                    }
                    if ($this->repeatKey === $key) {
                        $this->repeatKey = null;
                    }
                    if ($known) {
                        $this->forcedKeys[$key] = true;
                        $this->pending[] = new StagedProgressReverted($key);
                    }
                    $this->dirty = true;
                }
            } elseif (!$known && !$queued) {
                // A restored state (a save written into the resident world before the load is
                // announced, a developer's jump, a new area): it applies at once, wherever the
                // player stands.
                $this->settled[$key] = true;
                $this->forcedKeys[$key] = true;
                $this->dirty = true;
            }
        }
    }

    private function advance(World $world, float $dt, ?Vec3 $player): void
    {
        $reduced = (bool) ($this->reducedMotion)();

        if ($this->demoKey !== null) {
            $this->demoTime += $dt;
            $over = $this->demoTime >= $this->demoDuration;
            if ($over || $reduced || $this->distance($world, $this->demoKey, $player) > $this->farDistance) {
                $this->settled[$this->demoKey] = true;
                $this->pending[] = new StagedDemonstrationFinished($this->demoKey, !$over);
                $this->demoKey = null;
                $this->repeatClock = 0.0;
                $this->dirty = true;
            }

            return;
        }

        if ($this->queue !== []) {
            if (($this->hold)()) {
                return;
            }
            while ($this->demoKey === null && $this->queue !== []) {
                $key = array_shift($this->queue);
                $this->repeatKey = null;
                $this->dirty = true;
                // Taken back before it was shown, e.g. while its area was away.
                if (!($this->progress)($key)) {
                    continue;
                }
                if ($reduced || !in_array($key, $this->keys, true) || $this->distance($world, $key, $player) > $this->farDistance) {
                    $this->settled[$key] = true;
                    continue;
                }
                $this->demoKey = $key;
                $this->demoTime = 0.0;
                $this->demoDuration = $this->durationOf($key);
                $this->pending[] = new StagedDemonstrationStarted($key, $this->demoDuration);
            }

            return;
        }

        $this->advanceRepeat($world, $dt, $player, $reduced);
    }

    private function advanceRepeat(World $world, float $dt, ?Vec3 $player, bool $reduced): void
    {
        if ($this->repeatKey !== null) {
            $this->repeatTime += $dt;
            if ($reduced || $this->repeatTime >= $this->repeatLength
                || $this->distance($world, $this->repeatKey, $player) > $this->repeatDistance) {
                $this->repeatKey = null;
                $this->dirty = true;
            }

            return;
        }
        if ($this->repeatKeys === [] || $reduced || ($this->hold)()) {
            return;
        }
        $near = [];
        foreach ($this->repeatKeys as $key) {
            // A running key moves anyway and would only block the one repeat slot.
            if (isset($this->settled[$key]) && !isset($this->runTimes[$key]) && $this->distance($world, $key, $player) <= $this->repeatDistance) {
                $near[] = $key;
            }
        }
        if ($near === []) {
            return;
        }
        $this->repeatClock += $dt;
        if ($this->repeatClock < $this->repeatInterval) {
            return;
        }
        $this->repeatClock = 0.0;
        $this->repeatKey = $near[$this->repeatTurn++ % count($near)];
        $this->repeatTime = 0.0;
        $this->repeatLength = $this->repeatDurationOf($this->repeatKey);
        $this->dirty = true;
    }

    /**
     * The running clocks: a key starts at zero in the update that finds it settled, then counts while the
     * player is within the far distance. Reduced motion stops every run.
     */
    private function advanceRunning(World $world, float $dt, ?Vec3 $player): void
    {
        if ($this->runKeys === []) {
            return;
        }
        $reduced = (bool) ($this->reducedMotion)();
        foreach ($this->runKeys as $key) {
            if ($reduced || !isset($this->settled[$key]) || !$this->isRun($key)) {
                if (isset($this->runTimes[$key])) {
                    unset($this->runTimes[$key]);
                    $this->dirty = true;
                }
            } elseif (!isset($this->runTimes[$key])) {
                $this->runTimes[$key] = 0.0;
                $this->dirty = true;
            } elseif ($this->distance($world, $key, $player) <= $this->farDistance) {
                $this->runTimes[$key] += $dt;
            }
        }
    }

    private function isRun(string $key): bool
    {
        foreach ($this->driversOf($key) as $driver) {
            if ($driver->runs($key)) {
                return true;
            }
        }

        return false;
    }

    /** What a driver says, else the declared duration, else the last declared time plus the tail. */
    private function durationOf(string $key): float
    {
        $driven = null;
        foreach ($this->driversOf($key) as $driver) {
            $duration = $driver->duration($key);
            if ($duration !== null) {
                $driven = max($driven ?? 0.0, $duration);
            }
        }
        if ($driven !== null) {
            return $driven;
        }
        $declared = ($this->declared[$key] ?? null)?->duration;
        if ($declared !== null) {
            return $declared;
        }
        $last = 0.0;
        foreach ($this->parts as $ref) {
            if ($ref->part->key === $key && !$ref->part->late) {
                $last = max($last, $ref->part->onAt ?? 0.0, $ref->part->offAt ?? 0.0);
            }
        }
        foreach ($this->movers as $ref) {
            if ($ref->mover->key === $key) {
                $last = max($last, $ref->arrival);
            }
        }

        return $last > 0.0 ? $last + $this->tailSeconds : 0.0;
    }

    private function repeatDurationOf(string $key): float
    {
        $driven = null;
        foreach ($this->driversOf($key) as $driver) {
            $duration = $driver->repeatDuration($key);
            if ($duration !== null) {
                $driven = max($driven ?? 0.0, $duration);
            }
        }
        if ($driven !== null) {
            return $driven;
        }
        $length = 0.0;
        foreach ($this->movers as $ref) {
            if ($ref->mover->key === $key && $ref->mover->repeats) {
                $length = max($length, $ref->repeatDuration());
            }
        }

        return $length;
    }

    /** @return array<string, StagedDriver> the registered drivers the parts and movers of $key name */
    private function driversOf(string $key): array
    {
        $found = [];
        foreach ($this->drivenParts as $ref) {
            if ($ref->part->key === $key && isset($this->drivers[$ref->part->driver])) {
                $found[$ref->part->driver] = $this->drivers[$ref->part->driver];
            }
        }
        foreach ($this->movers as $ref) {
            if ($ref->mover->key === $key && isset($this->drivers[$ref->mover->driver])) {
                $found[$ref->mover->driver] = $this->drivers[$ref->mover->driver];
            }
        }

        return $found;
    }

    // ─── Distance ─────────────────────────────────────────────────────────

    /** Horizontal distance of the player from the key's anchor; 0 without a player or an anchor. */
    private function distance(World $world, string $key, ?Vec3 $player): float
    {
        if ($player === null) {
            return 0.0;
        }
        $anchor = array_key_exists($key, $this->anchors) ? $this->anchors[$key] : $this->anchorOf($world, $key);
        if ($anchor === null) {
            return 0.0;
        }
        $dx = $player->x - $anchor[0];
        $dz = $player->z - $anchor[1];

        return sqrt($dx * $dx + $dz * $dz);
    }

    /** @return array{float, float}|null */
    private function anchorOf(World $world, string $key): ?array
    {
        $declared = ($this->declared[$key] ?? null)?->anchor;
        if ($declared !== null) {
            return $this->anchors[$key] = [$declared->x, $declared->z];
        }

        $positions = [];
        $parented = false;
        foreach ($this->parts as $ref) {
            if ($ref->part->key === $key && $ref->transform !== null) {
                $parented = $parented || $ref->transform->parentEntityId !== null;
                $positions[] = self::positionOf($ref->transform);
            }
        }
        foreach ($this->movers as $ref) {
            if ($ref->mover->key === $key) {
                $parented = $parented || $ref->transform->parentEntityId !== null;
                $positions[] = $ref->transform->parentEntityId === null ? $ref->rest : $ref->transform->getWorldPosition();
            }
        }
        // A key only signals use sits where their entities are.
        if ($positions === []) {
            foreach ($this->signals as [$id, $signal]) {
                $transform = $signal->key === $key ? $world->tryGetComponent($id, Transform3D::class) : null;
                if ($transform !== null) {
                    $parented = $parented || $transform->parentEntityId !== null;
                    $positions[] = self::positionOf($transform);
                }
            }
        }
        // A key that only counts toward other parts sits where those parts are.
        if ($positions === []) {
            foreach ($this->parts as $ref) {
                if ($ref->transform !== null && in_array($key, $ref->part->countKeys, true)) {
                    $parented = $parented || $ref->transform->parentEntityId !== null;
                    $positions[] = self::positionOf($ref->transform);
                }
            }
        }
        $anchor = null;
        if ($positions !== []) {
            $x = 0.0;
            $z = 0.0;
            foreach ($positions as $position) {
                $x += $position->x;
                $z += $position->z;
            }
            $anchor = [$x / count($positions), $z / count($positions)];
        }
        // A child's world matrix is only valid after the first Transform3DSystem pass.
        if (!$parented || $this->settledTransforms) {
            $this->anchors[$key] = $anchor;
        }

        return $anchor;
    }

    private static function positionOf(Transform3D $transform): Vec3
    {
        return $transform->parentEntityId === null ? $transform->position : $transform->getWorldPosition();
    }

    // ─── Parts ────────────────────────────────────────────────────────────

    /**
     * The parts whose look may have changed since the last apply: all of them after a state change,
     * else those on the running clock, those a driver decides and those the player held back.
     *
     * @return array<int, StagedPartRef>
     */
    private function partsToEvaluate(): array
    {
        if ($this->dirty) {
            return $this->parts;
        }
        $timed = $this->demoKey !== null ? ($this->timedParts[$this->demoKey] ?? []) : [];
        if ($this->held === []) {
            if ($this->drivenParts === []) {
                return $timed;
            }
            if ($timed === []) {
                return $this->drivenParts;
            }
        }
        $found = [];
        foreach ([$timed, $this->drivenParts, ...array_map(fn (string $group): array => $this->groups[$group] ?? [], $this->held)] as $list) {
            foreach ($list as $ref) {
                $found[$ref->entityId] = $ref;
            }
        }

        return $found;
    }

    private function applyParts(?Vec3 $player, ?CharacterController3D $controller): void
    {
        $evaluate = $this->partsToEvaluate();
        $this->held = [];
        if ($evaluate === []) {
            $this->forced = false;
            $this->forcedKeys = [];

            return;
        }

        $started = $this->settled;
        if ($this->demoKey !== null) {
            $started[$this->demoKey] = true;
        }

        /** @var array<string, list<array{StagedPartRef, bool}>> $changes */
        $changes = [];
        /** @var array<string, true> $forcedGroups */
        $forcedGroups = [];
        /** @var array<string, true> $oldGroups groups with a change on a part that was applied before */
        $oldGroups = [];
        foreach ($evaluate as $ref) {
            $shown = $this->shown($ref, $started);
            if (!$ref->differs($shown)) {
                $this->applied[$ref->part] = true;
                continue;
            }
            $changes[$ref->group][] = [$ref, $shown];
            if ($this->forced || $this->isForced($ref->part)) {
                $forcedGroups[$ref->group] = true;
            }
            if (isset($this->applied[$ref->part])) {
                $oldGroups[$ref->group] = true;
            }
        }
        $this->forced = false;
        $this->forcedKeys = [];

        foreach ($changes as $group => $list) {
            // A group whose changes are all first applies has nothing the player could be standing on yet.
            if ($player !== null && isset($oldGroups[$group]) && !isset($forcedGroups[$group])) {
                foreach ($this->groups[$group] as $ref) {
                    if ($this->playerOn($ref, $player, $controller)) {
                        $this->held[] = $group;
                        continue 2;
                    }
                }
            }
            foreach ($list as [$ref, $shown]) {
                $ref->apply($shown);
                $this->applied[$ref->part] = true;
            }
        }
    }

    private function isForced(StagedPart $part): bool
    {
        if ($this->forcedKeys === []) {
            return false;
        }
        if ($this->releaseAllOnSilentChange) {
            return true;
        }
        if (isset($this->forcedKeys[$part->key])) {
            return true;
        }
        foreach ($part->countKeys as $key) {
            if (isset($this->forcedKeys[$key])) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, true> $started keys that are settled or demonstrating */
    private function shown(StagedPartRef $ref, array $started): bool
    {
        $part = $ref->part;
        $key = $part->key;
        $demonstrating = $key !== '' && $this->demoKey === $key;

        if ($part->driver !== '' && isset($this->drivers[$part->driver])) {
            $driver = $this->drivers[$part->driver];
            [$phase, $time] = match (true) {
                $demonstrating => [StagedPhase::Demonstrating, $this->demoTime],
                isset($this->runTimes[$key]) && $driver->runs($key) => [StagedPhase::Running, $this->runTimes[$key]],
                isset($this->settled[$key]) => [StagedPhase::Settled, 0.0],
                default => [StagedPhase::Rest, 0.0],
            };
            $shown = $driver->shown($ref->entityId, $part, $phase, $time);
            if ($shown !== null) {
                return $shown;
            }
        }
        if ($part->settledShown !== null && isset($this->settled[$key])) {
            return $part->settledShown;
        }

        $set = $part->late ? $this->settled : $started;
        $on = $key === '' || isset($set[$key]);
        if ($on && $part->minCount > 0) {
            $count = 0;
            foreach ($part->countKeys as $counted) {
                if (isset($set[$counted])) {
                    $count++;
                }
            }
            $on = $count >= $part->minCount;
        }
        if ($on && !$part->late && $key !== '') {
            if ($demonstrating) {
                $on = ($part->onAt === null || $this->demoTime >= $part->onAt)
                    && ($part->offAt === null || $this->demoTime < $part->offAt);
            } else {
                $on = $part->offAt === null;
            }
        }

        return $part->shownWhenOn === $on;
    }

    /** Whether the player stands on the part's collider (or just above it) or overlaps it, whatever state it is in. */
    private function playerOn(StagedPartRef $ref, Vec3 $position, ?CharacterController3D $controller): bool
    {
        if (!$ref->hasSwitchedCollider()) {
            return false;
        }
        if ($controller !== null && $controller->isGrounded && $controller->groundEntityId === $ref->entityId) {
            return true;
        }
        if ($ref->box === null || $ref->transform === null) {
            return false;
        }
        $halfHeight = ($controller->height ?? 1.8) / 2.0;
        $radius = ($controller->radius ?? 0.3) + $this->standingMargin;

        // The player's feet and head in the box's own axes, so turned and pitched boxes are measured exactly.
        $matrix = $ref->transform->getWorldMatrix();
        $offset = $ref->box->offset;
        $centre = $matrix->transformPoint($offset);
        $half = [$ref->box->size->x / 2.0, $ref->box->size->y / 2.0, $ref->box->size->z / 2.0];
        $local = [];
        foreach ([[1.0, 0.0, 0.0], [0.0, 1.0, 0.0], [0.0, 0.0, 1.0]] as $i => [$ax, $ay, $az]) {
            $tip = $matrix->transformPoint(new Vec3($offset->x + $ax, $offset->y + $ay, $offset->z + $az));
            $axis = $tip->sub($centre);
            $scale = max(1.0e-6, $axis->length());
            $unit = $axis->mul(1.0 / $scale);
            $extent = $half[$i] * $scale;
            $feet = (new Vec3($position->x, $position->y - $halfHeight, $position->z))->sub($centre)->dot($unit);
            $head = (new Vec3($position->x, $position->y + $halfHeight, $position->z))->sub($centre)->dot($unit);
            $local[$i] = [min($feet, $head), max($feet, $head), $extent];
        }
        [[$x0, $x1, $hx], [$y0, $y1, $hy], [$z0, $z1, $hz]] = $local;

        return $x1 >= -$hx - $radius && $x0 <= $hx + $radius
            && $z1 >= -$hz - $radius && $z0 <= $hz + $radius
            && $y1 >= -$hy - $this->standingMargin && $y0 <= $hy + $this->standingReach;
    }

    // ─── Movers ───────────────────────────────────────────────────────────

    private function applyMovers(): void
    {
        foreach ($this->movers as $ref) {
            $mover = $ref->mover;
            $demonstrating = $this->demoKey === $mover->key;
            $repeating = $mover->repeats && $this->repeatKey === $mover->key;
            $driver = $mover->driver !== '' ? ($this->drivers[$mover->driver] ?? null) : null;
            if (!$this->dirty && !$demonstrating && !$repeating && $driver === null) {
                continue;
            }
            $settled = isset($this->settled[$mover->key]);

            if ($driver !== null) {
                [$phase, $time] = match (true) {
                    $demonstrating => [StagedPhase::Demonstrating, $this->demoTime],
                    isset($this->runTimes[$mover->key]) && $driver->runs($mover->key) => [StagedPhase::Running, $this->runTimes[$mover->key]],
                    $repeating => [StagedPhase::Repeating, $this->repeatTime],
                    $settled => [StagedPhase::Settled, 0.0],
                    default => [StagedPhase::Rest, 0.0],
                };
                $pose = $driver->pose($ref->entityId, $mover, $ref->rest, $ref->restRotation, $phase, $time);
                if ($pose !== null) {
                    self::move($ref->transform, $pose->position, $pose->rotation);
                    continue;
                }
            }

            if ($demonstrating) {
                self::move($ref->transform, $ref->demonstrationPosition($this->demoTime), $ref->demonstrationRotation($this->demoTime));
            } elseif ($repeating) {
                $fraction = $ref->repeatFraction($this->repeatTime);
                self::move($ref->transform, $ref->positionAlong($fraction), $ref->rotationAt($fraction));
            } elseif ($settled) {
                self::move($ref->transform, $ref->end, $ref->endRotation);
            } else {
                self::move($ref->transform, $ref->rest, $ref->restRotation);
            }
        }
    }

    // ─── Signals ──────────────────────────────────────────────────────────

    /** Written every update: the signals of an entity may arrive after the key's state last changed. */
    private function applySignals(World $world): void
    {
        foreach ($this->signals as [$id, $signal]) {
            $world->tryGetComponent(SignalSource::of($world, $id, $signal->source), Signals::class)?->set(
                $signal->channel,
                isset($this->settled[$signal->key]) || $this->demoKey === $signal->key,
            );
        }
    }

    /** Write only on change: an assignment marks the transform dirty. */
    private static function move(Transform3D $transform, Vec3 $position, Quaternion $rotation): void
    {
        if (!$transform->position->equals($position)) {
            $transform->position = clone $position;
        }
        if (!$transform->rotation->equals($rotation)) {
            $transform->rotation = clone $rotation;
        }
    }

    // ─── Index ────────────────────────────────────────────────────────────

    private function refresh(World $world): void
    {
        if (!isset($this->observed[$world])) {
            $this->observe($world);
            $this->observed[$world] = true;
            $this->stale = true;
        }
        $current = !$this->stale && $this->indexed?->get() === $world;
        if ($current && $this->dormancy === $world->dormancyVersion()) {
            return;
        }
        $this->dormancy = $world->dormancyVersion();
        $pools = [
            $world->componentPool(StagedPart::class),
            $world->componentPool(StagedMover::class),
            $world->componentPool(StagedDemonstration::class),
            $world->componentPool(StagedSignal::class),
        ];
        // Something else went to sleep or woke: an untouched pool compares at once.
        if ($current && $pools === $this->pools) {
            return;
        }
        $this->pools = $pools;
        $this->stale = false;
        $this->indexed = \WeakReference::create($world);
        $this->rebuild($world);
    }

    private function observe(World $world): void
    {
        $changed = function (): void {
            $this->stale = true;
        };
        foreach ([StagedPart::class, StagedMover::class, StagedDemonstration::class, StagedSignal::class] as $class) {
            $world->observe($class, $changed, $changed);
        }
        // What the index caches of a staged entity may arrive or leave after the staged component.
        $weak = \WeakReference::create($world);
        $related = function (int $entityId, ComponentInterface $component) use ($weak): void {
            if ($this->stale) {
                return;
            }
            $world = $weak->get();
            if ($world !== null && ($world->hasComponent($entityId, StagedPart::class) || $world->hasComponent($entityId, StagedMover::class))) {
                $this->stale = true;
            }
        };
        foreach ([MeshRenderer::class, BoxCollider3D::class, MeshCollider3D::class, Transform3D::class] as $class) {
            $world->observe($class, $related, $related);
        }
    }

    private function dropIndex(): void
    {
        $this->parts = [];
        $this->groups = [];
        $this->drivenParts = [];
        $this->timedParts = [];
        $this->held = [];
        $this->movers = [];
        $this->signals = [];
        $this->runKeys = [];
        $this->declared = [];
        $this->keys = [];
        $this->repeatKeys = [];
        $this->anchors = [];
        $this->settledTransforms = false;
    }

    private function rebuild(World $world): void
    {
        $this->dropIndex();
        $this->dirty = true;
        $keys = [];
        $bound = [];

        foreach ($world->componentPool(StagedPart::class) as $id => $part) {
            /** @var StagedPart $part */
            $ref = new StagedPartRef(
                entityId: $id,
                part: $part,
                mesh: $world->tryGetComponent($id, MeshRenderer::class),
                box: $world->tryGetComponent($id, BoxCollider3D::class),
                meshCollider: $world->tryGetComponent($id, MeshCollider3D::class),
                transform: $world->tryGetComponent($id, Transform3D::class),
                group: $part->group !== '' ? 'g:' . $part->group : 'e:' . $id,
            );
            $this->parts[] = $ref;
            $this->groups[$ref->group][] = $ref;
            if ($part->key !== '') {
                $keys[$part->key] = true;
            }
            foreach ($part->countKeys as $key) {
                $keys[$key] = true;
            }
            if ($part->key !== '' && ($part->onAt !== null || $part->offAt !== null)) {
                $this->timedParts[$part->key][] = $ref;
            }
            if ($part->driver !== '') {
                $this->drivenParts[] = $ref;
                $bound[$part->driver]['parts'][$id] = $part;
            }
        }

        $repeat = [];
        foreach ($world->componentPool(StagedMover::class) as $id => $mover) {
            /** @var StagedMover $mover */
            $transform = $world->tryGetComponent($id, Transform3D::class);
            if ($transform === null) {
                continue;
            }
            $this->movers[] = new StagedMoverRef($id, $mover, $transform);
            if ($mover->key !== '') {
                $keys[$mover->key] = true;
                if ($mover->repeats) {
                    $repeat[$mover->key] = true;
                }
            }
            if ($mover->driver !== '') {
                $bound[$mover->driver]['movers'][$id] = $mover;
            }
        }

        foreach ($world->componentPool(StagedDemonstration::class) as $demonstration) {
            /** @var StagedDemonstration $demonstration */
            $this->declared[$demonstration->key] ??= $demonstration;
        }

        foreach ($world->componentPool(StagedSignal::class) as $id => $signal) {
            /** @var StagedSignal $signal */
            $this->signals[] = [$id, $signal];
            if ($signal->key !== '') {
                $keys[$signal->key] = true;
            }
        }

        $driven = [];
        foreach ($this->drivenParts as $ref) {
            $driven[$ref->part->key] = true;
        }
        foreach ($this->movers as $ref) {
            if ($ref->mover->driver !== '') {
                $driven[$ref->mover->key] = true;
            }
        }
        unset($driven['']);
        $this->runKeys = array_map('strval', array_keys($driven));

        // PHP turns numeric string array keys into ints: keys stay strings.
        $this->keys = array_map('strval', array_keys($keys));
        $this->repeatKeys = array_map('strval', array_keys($repeat));

        foreach ($this->drivers as $id => $driver) {
            $driver->bind($bound[$id]['parts'] ?? [], $bound[$id]['movers'] ?? []);
        }
    }

    private static function firstCharacter(World $world): ?int
    {
        foreach ($world->componentPool(CharacterController3D::class) as $id => $_) {
            if ($world->hasComponent($id, Transform3D::class)) {
                return $id;
            }
        }

        return null;
    }

    private function dispatchPending(): void
    {
        while ($this->pending !== []) {
            $event = array_shift($this->pending);
            $this->events?->dispatch($event);
        }
    }
}
