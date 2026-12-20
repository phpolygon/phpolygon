<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\EntityRef;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * The curtain of a roller shutter gate: it rolls up into a drum above the opening and
 * comes down again. Driven by {@see \PHPolygon\System\RollerShutterSystem}; built by
 * {@see \PHPolygon\Prefab\Door\RollerShutterBuilder}.
 *
 * The component sits on the curtain entity itself, whose `Transform3D` is the middle of
 * the opening's bottom edge while closed (width along local X, passage along local Z)
 * and rises by {@see $lift}. The system is the sole writer of that position's height, of
 * the entity's MeshRenderer mesh and visibility and of its BoxCollider3D. The entity is
 * a top-level one with a yaw-only rotation of its own: a box collider turned through a
 * parent collides as its world AABB.
 *
 * **Opening.** Three triggers, each switched on its own and combinable: {@see $proximity}
 * (a body within {@see $approachRadius}), {@see $manual} ({@see press()}) and
 * {@see $command} ({@see hold()} and the bool channel {@see $holdChannel}). With all off,
 * or while {@see $locked}, nothing opens it. A closed gate waits {@see $openDelay}; an
 * open one closes {@see $closeDelay} after the last trigger, or with {@see $autoClose}
 * off stays open until {@see close()}, {@see press()} or {@see lock()}. Without any reason
 * to be open it goes to its rest state ({@see $restOpen}).
 *
 * **Closing onto something** is {@see $obstruction}: by default it goes up again.
 *
 * The defaults (opens on approach from both sides, never closes onto a body) lock nobody
 * in. That is a property of the defaults: a game that locks a gate, switches triggers
 * off, opens from one side only or lets it crush gets exactly that.
 */
#[Serializable]
#[Category('Gameplay')]
class RollerShutter extends AbstractComponent
{
    /** Clear width of the opening (m). */
    #[Property]
    public float $width = 4.0;

    /** Clear height of the opening (m). */
    #[Property]
    public float $height = 4.0;

    /** Thickness of the curtain and its collider (m). */
    #[Property]
    public float $thickness = 0.06;

    /** Height of one slat (m). */
    #[Property]
    public float $slatHeight = 0.2;

    /** Height of the drum casing above the opening (m); at least one slat. */
    #[Property]
    public float $drumHeight = 0.45;

    /** Depth of the drum casing (m); more than the curtain's thickness. */
    #[Property]
    public float $drumDepth = 0.45;

    /** Width of the guide rails beside the opening (m); 0 = no rails. */
    #[Property]
    public float $railWidth = 0.0;

    /** Depth of the guide rails (m). */
    #[Property]
    public float $railDepth = 0.16;

    /** Speed of the bottom edge going up (m/s). */
    #[Property]
    public float $openSpeed = 1.0;

    /** Speed of the bottom edge coming down (m/s). */
    #[Property]
    public float $closeSpeed = 1.0;

    /** What the moving leaf is: slats rolling into a drum (default) or a rigid portcullis. */
    #[Property]
    public RollerShutterLeaf $leaf = RollerShutterLeaf::Slats;

    /** Portcullis: width of a vertical bar and of a horizontal rail's height (m). */
    #[Property]
    public float $barWidth = 0.06;

    /** Portcullis: distance between the vertical bars (m, centre to centre, at most; the bars are spread evenly). */
    #[Property]
    public float $barSpacing = 0.25;

    /** Portcullis: distance between the horizontal rails (m). */
    #[Property]
    public float $railSpacing = 0.9;

    /** Portcullis: height of a horizontal rail (m). */
    #[Property]
    public float $railHeight = 0.08;

    /** Portcullis: height of the spikes at the bottom of the bars (m); 0 = blunt bars. */
    #[Property]
    public float $spikeHeight = 0.18;

    /** Portcullis: hide the leaf once the gate is fully open (it vanishes into a slot the game draws). Off: it stays drawn above the opening. */
    #[Property]
    public bool $hideWhenOpen = false;

    /** Where the gate goes when nothing wants it open. May be changed at run time. */
    #[Property]
    public bool $restOpen = false;

    // ─── Opening ─────────────────────────────────────────────────────────

    /** Bodies coming near open the gate. */
    #[Property]
    public bool $proximity = true;

    /**
     * A body this near the opening (m, horizontally) opens the gate. A body touching the
     * curtain counts however small this is.
     */
    #[Property]
    public float $approachRadius = 2.5;

    #[Property]
    public RollerShutterSides $sides = RollerShutterSides::Both;

    /** Whether characters ({@see CharacterController3D}) without a {@see GateActivator} open the gate. */
    #[Property]
    public bool $openForCharacters = true;

    /** @var list<string> {@see GateActivator::$group}s that open the gate; empty = every one */
    #[Property]
    public array $openForGroups = [];

    /** The game may work the gate by a button or use key: {@see press()}. */
    #[Property]
    public bool $manual = false;

    /** The game may hold the gate open: {@see hold()} and {@see $holdChannel}. */
    #[Property]
    public bool $command = true;

    /** Bool channel of {@see Signals} that holds the gate open while on; '' = none. */
    #[Property]
    public string $holdChannel = 'open';

    /** Entity holding the {@see Signals}; null = this entity, or its nearest ancestor that has them. */
    #[Property]
    #[EntityRef]
    public ?int $source = null;

    /** Ignores every trigger. */
    #[Property]
    public bool $locked = false;

    /** Seconds between a trigger and a closed gate starting to open. */
    #[Property]
    public float $openDelay = 0.0;

    /** Off: once opened by a trigger it stays open. */
    #[Property]
    public bool $autoClose = true;

    /** Seconds the gate stays open after the last reason to be open. */
    #[Property]
    public float $closeDelay = 1.5;

    // ─── Closing onto something ──────────────────────────────────────────

    #[Property]
    public RollerShutterObstruction $obstruction = RollerShutterObstruction::Reverse;

    /** Depth kept free on each side of the curtain (m) by {@see RollerShutterObstruction::Reverse} and Stop. */
    #[Property]
    public float $clearance = 0.5;

    /** Whether characters without a {@see GateActivator} are in the way (and can be crushed). */
    #[Property]
    public bool $blockForCharacters = true;

    /** @var list<string> {@see GateActivator::$group}s that are in the way; empty = every one */
    #[Property]
    public array $blockForGroups = [];

    /** Whether dynamic rigid bodies with a box collider are in the way. */
    #[Property]
    public bool $blockForRigidBodies = true;

    /** Damage to the {@see Health} of a body a crushing curtain catches. */
    #[Property]
    public float $crushDamage = 1.0;

    // ─── State ───────────────────────────────────────────────────────────

    /** How far the bottom edge is above its closed position (m), 0 .. {@see $height}. */
    #[Property]
    public float $lift = 0.0;

    /** Kept open by {@see press()}, or because a trigger opened a gate without {@see $autoClose}. */
    #[Property]
    public bool $latched = false;

    #[Hidden]
    public RollerShutterState $state = RollerShutterState::Closed;

    /** @var array<string, true> reasons of {@see hold()} still in force */
    #[Hidden]
    public array $holds = [];

    /** Seconds left of {@see $closeDelay}. */
    #[Hidden]
    public float $delayLeft = 0.0;

    /** Seconds a trigger has been waiting on the closed gate ({@see $openDelay}). */
    #[Hidden]
    public float $waited = 0.0;

    /** @var array<int, true> bodies the curtain caught in this closing, each reported once */
    #[Hidden]
    public array $caught = [];

    /** @var array<int, true> caught bodies that have not left the curtain yet; the collider stays clear of them */
    #[Hidden]
    public array $pinned = [];

    /** Height of the closed curtain's bottom edge, taken from the transform on the first update. */
    #[Hidden]
    public ?float $floorY = null;

    /** Bottom of the collider above the closed floor as written last; differs from the lift only over a caught body. */
    #[Hidden]
    public float $colliderBottom = 0.0;

    public function __construct(
        float $width = 4.0,
        float $height = 4.0,
        float $thickness = 0.06,
        float $openSpeed = 1.0,
        ?float $closeSpeed = null,
        bool $restOpen = false,
        float $approachRadius = 2.5,
    ) {
        $this->width = $width;
        $this->height = $height;
        $this->thickness = $thickness;
        $this->openSpeed = $openSpeed;
        $this->closeSpeed = $closeSpeed ?? $openSpeed;
        $this->restOpen = $restOpen;
        $this->approachRadius = $approachRadius;
    }

    /**
     * Keep the gate open until {@see release()} of the same reason: for something the gate
     * cannot see by itself, such as a carrier on its way. Holding twice is one hold.
     */
    public function hold(string $reason = 'game'): void
    {
        $this->holds[$reason] = true;
    }

    public function release(string $reason = 'game'): void
    {
        unset($this->holds[$reason]);
    }

    /** Whether a {@see hold()} is in force (the signal channel is not counted). */
    public function isHeld(): bool
    {
        return $this->holds !== [];
    }

    /**
     * A button or use key: opens a shut gate, closes an open or opening one. The game
     * decides who may press and from where. False if the gate does not take it (locked,
     * or not {@see $manual}).
     */
    public function press(): bool
    {
        if (!$this->manual || $this->locked) {
            return false;
        }
        if ($this->latched || $this->state === RollerShutterState::Open || $this->state === RollerShutterState::Opening) {
            $this->close();
        } else {
            $this->latched = true;
        }

        return true;
    }

    /** Stop keeping it open and do not wait for {@see $closeDelay}. A trigger still in force opens it again. */
    public function close(): void
    {
        $this->latched = false;
        $this->delayLeft = 0.0;
    }

    /** Ignore every trigger from now on and go to the rest state. */
    public function lock(): void
    {
        $this->locked = true;
        $this->close();
    }

    public function unlock(): void
    {
        $this->locked = false;
    }

    /** @return list<int> entities the curtain has caught in this closing */
    public function caughtBodies(): array
    {
        return array_keys($this->caught);
    }

    /** 0 = closed, 1 = fully open. */
    public function openFraction(): float
    {
        return $this->height > 0.0 ? max(0.0, min(1.0, $this->lift / $this->height)) : 0.0;
    }

    public function isMoving(): bool
    {
        return $this->state === RollerShutterState::Opening || $this->state === RollerShutterState::Closing;
    }
}
