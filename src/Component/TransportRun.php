<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\EntityRef;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Polyline;
use PHPolygon\Math\Vec3;
use PHPolygon\Transport\CargoOrder;
use PHPolygon\Transport\TransportCycle;
use PHPolygon\Transport\TransportEquipment;
use PHPolygon\Transport\TransportState;
use PHPolygon\Transport\TransportTier;

/**
 * Load - drive - unload - return on the {@see RouteFollower} of the same entity: the route
 * runs from the source to the destination, this component replaces the follower's own
 * speed, stops and end behaviour. Driven by {@see \PHPolygon\System\RouteFollowerSystem}.
 *
 * Everything follows from the parameters, the follower's clock and what earlier equipment
 * already moved ({@see $deliveredBefore}).
 *
 * Cargo items are optional: a pool of entities with one per cargo slot, as children of the
 * carrier marked {@see TransportItem} (or listed in {@see $items}). Source and destination
 * slots are world space, carrier slots local to the carrier. The pool shows the items of
 * the current trip; the stock left at the source and the growing pile at the destination
 * are the game's to show, from {@see state()}. The carrier must have unit scale.
 *
 * Slots are listed bottom up. With the default {@see CargoOrder::Stack} nothing is ever taken
 * from under another item.
 */
#[Serializable]
#[Category('Motion')]
class TransportRun extends AbstractComponent
{
    /** @var list<float> manual equipment, {@see TransportEquipment::toList()} */
    #[Property]
    public array $manual = [];

    /** @var list<float> machine equipment */
    #[Property]
    public array $machine = [];

    /** The equipment in use. Change it with {@see useTier()}. */
    #[Property]
    public TransportTier $tier = TransportTier::Manual;

    /** Equipment to change to when the running trip is over. */
    #[Property]
    public ?TransportTier $requestedTier = null;

    /** Order of loading and unloading. */
    #[Property]
    public CargoOrder $cargoOrder = CargoOrder::Stack;

    /** The whole load; null = endless supply. */
    #[Property]
    public ?int $totalItems = null;

    /** Items delivered before the last change of equipment. */
    #[Property]
    public int $deliveredBefore = 0;

    /** Metres driven before the last change of equipment. */
    #[Property]
    public float $travelBefore = 0.0;

    /** @var list<float> flat x, y, z per source slot, world space */
    #[Property]
    public array $sourceSlots = [];

    /** @var list<float> flat x, y, z per cargo slot, local to the carrier */
    #[Property]
    public array $carrierSlots = [];

    /** @var list<float> flat x, y, z per destination slot, world space */
    #[Property]
    public array $destinationSlots = [];

    /** Height of the arc a handled item moves along (m). */
    #[Property]
    public float $arcHeight = 0.0;

    /** @var list<int> item entity per cargo slot */
    #[Property]
    #[EntityRef(positional: true)]
    public array $items = [];

    /** As of the last update. */
    #[Hidden]
    public ?TransportState $state = null;

    /** @var array<int, bool> item entity => visibility last written */
    #[Hidden]
    public array $shown = [];

    #[Hidden]
    private ?TransportCycle $cycle = null;

    #[Hidden]
    private string $cycleKey = '';

    public function __construct(
        ?TransportEquipment $manual = null,
        ?TransportEquipment $machine = null,
        TransportTier $tier = TransportTier::Manual,
        ?int $totalItems = null,
        CargoOrder $cargoOrder = CargoOrder::Stack,
    ) {
        $this->cargoOrder = $cargoOrder;
        $this->manual = $manual === null ? [] : $manual->toList();
        $this->machine = $machine === null ? [] : $machine->toList();
        $this->tier = $tier;
        $this->totalItems = $totalItems;
    }

    /**
     * @param list<Vec3> $source world space
     * @param list<Vec3> $carrier local to the carrier
     * @param list<Vec3> $destination world space
     */
    public function setSlots(array $source, array $carrier, array $destination): void
    {
        $this->sourceSlots = Polyline::flatten($source);
        $this->carrierSlots = Polyline::flatten($carrier);
        $this->destinationSlots = Polyline::flatten($destination);
    }

    /** Change equipment: at once before the first departure, else when the running trip is over. */
    public function useTier(TransportTier $tier): void
    {
        $this->requestedTier = $tier === $this->tier ? null : $tier;
    }

    public function equipment(TransportTier $tier): TransportEquipment
    {
        return TransportEquipment::fromList($tier === TransportTier::Manual ? $this->manual : $this->machine);
    }

    /** The cycle of the equipment in use over a route of $length metres. */
    public function cycle(float $length): TransportCycle
    {
        $equipment = $this->equipment($this->tier);
        $left = $this->totalItems === null ? null : max(0, $this->totalItems - $this->deliveredBefore);
        $key = implode(',', [$length, $left ?? 'endless', $this->cargoOrder->value, ...$equipment->toList()]);
        if ($this->cycle === null || $key !== $this->cycleKey) {
            $this->cycle = new TransportCycle($length, $equipment, $left, $this->cargoOrder);
            $this->cycleKey = $key;
        }

        return $this->cycle;
    }

    public function state(): ?TransportState
    {
        return $this->state;
    }

    /** Items at the destination, earlier equipment included, as of the last update. */
    public function delivered(): int
    {
        return $this->deliveredBefore + ($this->state === null ? 0 : $this->state->delivered);
    }
}
