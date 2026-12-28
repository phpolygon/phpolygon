<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * Opt-in malfunctions for a {@see Weapon}: below a condition threshold a shot may
 * fail instead of firing, more often the worse the condition and the hotter the
 * weapon. At or above the threshold it never fails, however hot. A failed weapon
 * stays blocked until it has been cleared; nothing is ever destroyed.
 *
 * With {@see $overheatLock} reaching {@see $maxHeat} also blocks the weapon, in
 * any condition, until it has cooled to {@see $unlockHeat}.
 *
 * {@see \PHPolygon\System\WeaponSystem} runs it. Wearing the weapon down is the
 * game's rule: it writes {@see $condition}. Rolls are derived from {@see $seed}
 * and the roll counter, so a run can be reproduced. Times are fixed-60 Hz ticks.
 */
#[Serializable]
#[Category('Gameplay')]
class WeaponReliability extends AbstractComponent
{
    public const CHANCE_SCALE = 1_000_000;

    /** Current condition; higher is better. */
    #[Property]
    public int $condition;

    /** At this condition or above the weapon never fails. */
    #[Property]
    public int $reliableFrom;

    /** Failure chance per shot at condition 0 and a cold weapon, per million. */
    #[Property]
    public int $worstChance;

    /** Heat added by each shot. */
    #[Property]
    public int $heatPerShot;

    /** Heat lost each tick. */
    #[Property]
    public int $coolingPerTick;

    /** Upper limit of the heat. */
    #[Property]
    public int $maxHeat;

    /** How much full heat raises the failure chance, in percent (100 doubles it). */
    #[Property]
    public int $heatPenaltyPercent;

    /** Ticks it takes to clear a malfunction. */
    #[Property]
    public int $clearTicks;

    /** Start clearing at once instead of waiting for {@see $clearRequested}. */
    #[Property]
    public bool $autoClear;

    #[Property]
    public int $seed;

    /** The shot that reaches {@see $maxHeat} locks the trigger until the weapon has cooled. */
    #[Property]
    public bool $overheatLock;

    /** An overheated weapon fires again at this heat. */
    #[Property]
    public int $unlockHeat;

    /** Heat lost each tick while overheated; 0 = as {@see $coolingPerTick}. */
    #[Property]
    public int $overheatCoolingPerTick;

    // --- runtime state ---

    #[Hidden]
    public int $heat = 0;

    #[Hidden]
    public bool $jammed = false;

    #[Hidden]
    public bool $overheated = false;

    /** Number of times the weapon has locked from heat. */
    #[Hidden]
    public int $overheats = 0;

    /** Ticks left of a running clearing action; 0 = not clearing. */
    #[Hidden]
    public int $clearing = 0;

    /** Per-tick intent to clear; consumed by the weapon system. */
    #[Hidden]
    public bool $clearRequested = false;

    /** Number of rolls made; part of the random sequence. */
    #[Hidden]
    public int $rolls = 0;

    /** Number of malfunctions so far. */
    #[Hidden]
    public int $failures = 0;

    public function __construct(
        int $condition = 1000,
        int $reliableFrom = 700,
        int $worstChance = 150_000,
        int $heatPerShot = 40,
        int $coolingPerTick = 5,
        int $maxHeat = 1000,
        int $heatPenaltyPercent = 100,
        int $clearTicks = 90,
        bool $autoClear = false,
        int $seed = 0,
        bool $overheatLock = false,
        int $unlockHeat = 0,
        int $overheatCoolingPerTick = 0,
    ) {
        $this->condition = $condition;
        $this->reliableFrom = max(0, $reliableFrom);
        $this->worstChance = max(0, min(self::CHANCE_SCALE, $worstChance));
        $this->heatPerShot = max(0, $heatPerShot);
        $this->coolingPerTick = max(0, $coolingPerTick);
        $this->maxHeat = max(1, $maxHeat);
        $this->heatPenaltyPercent = max(0, $heatPenaltyPercent);
        $this->clearTicks = max(1, $clearTicks);
        $this->autoClear = $autoClear;
        $this->seed = $seed;
        $this->overheatLock = $overheatLock;
        $this->unlockHeat = max(0, $unlockHeat);
        $this->overheatCoolingPerTick = max(0, $overheatCoolingPerTick);
    }

    /** Jammed or overheated: pulling the trigger does nothing. */
    public function isBlocked(): bool
    {
        return $this->jammed || $this->overheated;
    }

    /** Failure chance of the next shot, per {@see self::CHANCE_SCALE}. */
    public function failureChance(): int
    {
        if ($this->condition >= $this->reliableFrom) {
            return 0;
        }
        $deficit = $this->reliableFrom - max(0, $this->condition);
        $chance = intdiv($this->worstChance * $deficit, max(1, $this->reliableFrom));
        $penalty = intdiv($this->heatPenaltyPercent * $this->heat, $this->maxHeat);

        return min(self::CHANCE_SCALE, intdiv($chance * (100 + $penalty), 100));
    }

    /** One tick: cool down and advance a clearing action. */
    public function tick(): void
    {
        $cooling = $this->overheated && $this->overheatCoolingPerTick > 0 ? $this->overheatCoolingPerTick : $this->coolingPerTick;
        $this->heat = max(0, $this->heat - $cooling);
        // Below the maximum in any case, or a lock at the maximum would never hold.
        if ($this->overheated && $this->heat <= min($this->unlockHeat, $this->maxHeat - 1)) {
            $this->overheated = false;
        }

        if ($this->jammed) {
            if ($this->clearing > 0) {
                if (--$this->clearing === 0) {
                    $this->jammed = false;
                }
            } elseif ($this->autoClear || $this->clearRequested) {
                $this->clearing = $this->clearTicks;
            }
        }
        $this->clearRequested = false;
    }

    /**
     * The weapon is about to fire: true when the shot happens, false when the
     * weapon is blocked or fails right now.
     */
    public function tryShot(): bool
    {
        if ($this->isBlocked()) {
            return false;
        }
        $chance = $this->failureChance();
        if ($chance > 0) {
            $hash = hash('xxh64', $this->seed . ':' . $this->rolls++);
            if (hexdec(substr($hash, 0, 12)) % self::CHANCE_SCALE < $chance) {
                $this->jammed = true;
                $this->failures++;
                $this->clearing = $this->autoClear ? $this->clearTicks : 0;

                return false;
            }
        }
        $this->heat = min($this->maxHeat, $this->heat + $this->heatPerShot);
        if ($this->overheatLock && $this->heat >= $this->maxHeat) {
            $this->overheated = true;
            $this->overheats++;
        }

        return true;
    }
}
