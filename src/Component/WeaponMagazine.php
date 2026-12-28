<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * Opt-in ammunition for a {@see Weapon}: a magazine, a reserve and a reload that
 * takes time. One shot takes one round, however many pellets it has; without
 * this component a weapon never runs out.
 *
 * {@see \PHPolygon\System\WeaponSystem} runs it. A reload tops the magazine up,
 * so the rounds still in it are kept. It does not clear a malfunction
 * ({@see WeaponReliability}); both can go on at once. Times are fixed-60 Hz ticks.
 */
#[Serializable]
#[Category('Gameplay')]
class WeaponMagazine extends AbstractComponent
{
    /** A {@see $reserve} that never runs out. */
    public const UNLIMITED = -1;

    #[Property]
    public int $capacity;

    /** Rounds in the magazine. */
    #[Property]
    public int $rounds;

    /** Rounds carried beside the magazine, or {@see self::UNLIMITED}. */
    #[Property]
    public int $reserve;

    /** Most the reserve holds. */
    #[Property]
    public int $maxReserve;

    #[Property]
    public int $reloadTicks;

    /**
     * Pulling the trigger on an empty magazine starts the reload. An
     * {@see Weapon::$autoFire} weapon does so whatever this says.
     */
    #[Property]
    public bool $autoReload;

    // --- runtime state ---

    /** Ticks left of the running reload; 0 = not reloading. */
    #[Hidden]
    public int $reloading = 0;

    /** Per-tick intent to reload; consumed by the weapon system. */
    #[Hidden]
    public bool $reloadRequested = false;

    /** Reloads completed. */
    #[Hidden]
    public int $reloads = 0;

    /** Trigger pulls that found the magazine empty, for the click. */
    #[Hidden]
    public int $dryPulls = 0;

    public function __construct(
        int $capacity = 30,
        ?int $rounds = null,
        int $reserve = 0,
        ?int $maxReserve = null,
        int $reloadTicks = 90,
        bool $autoReload = true,
    ) {
        $this->capacity = max(1, $capacity);
        $this->rounds = $rounds ?? $this->capacity;
        $this->reserve = max(self::UNLIMITED, $reserve);
        $this->maxReserve = $maxReserve ?? $this->reserve;
        $this->reloadTicks = max(1, $reloadTicks);
        $this->autoReload = $autoReload;
    }

    public function hasRounds(): bool
    {
        return $this->rounds > 0;
    }

    public function isReloading(): bool
    {
        return $this->reloading > 0;
    }

    /** How far the running reload is, 0 to 1; 0 when not reloading. */
    public function reloadProgress(): float
    {
        return $this->reloading > 0 ? max(0.0, 1.0 - $this->reloading / $this->reloadTicks) : 0.0;
    }

    /** False when a reload is running, the magazine is full or there is no reserve. */
    public function startReload(): bool
    {
        if ($this->reloading > 0 || $this->rounds >= $this->capacity || $this->reserve === 0) {
            return false;
        }
        $this->reloading = $this->reloadTicks;

        return true;
    }

    /** Break the reload off, e.g. when the weapon is put away; nothing moves. */
    public function cancelReload(): void
    {
        $this->reloading = 0;
    }

    /** Fill the magazine and the reserve at once. */
    public function refill(): void
    {
        $this->cancelReload();
        $this->rounds = $this->capacity;
        if ($this->reserve !== self::UNLIMITED) {
            $this->reserve = $this->maxReserve;
        }
    }

    /** Add rounds to the reserve, up to {@see $maxReserve}; returns how many were taken. */
    public function addReserve(int $rounds): int
    {
        if ($this->reserve === self::UNLIMITED) {
            return 0;
        }
        $taken = max(0, min($rounds, $this->maxReserve - $this->reserve));
        $this->reserve += $taken;

        return $taken;
    }

    /** One tick: advance the running reload or start a requested one. */
    public function tick(): void
    {
        if ($this->reloading > 0) {
            if (--$this->reloading === 0) {
                $moved = $this->capacity - $this->rounds;
                if ($this->reserve !== self::UNLIMITED) {
                    $moved = min($moved, $this->reserve);
                    $this->reserve -= $moved;
                }
                $this->rounds += $moved;
                $this->reloads++;
            }
        } elseif ($this->reloadRequested) {
            $this->startReload();
        }
        $this->reloadRequested = false;
    }
}
