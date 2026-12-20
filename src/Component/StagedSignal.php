<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\EntityRef;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * A bool channel of {@see Signals} that follows one progress key: on while the key is demonstrated
 * or settled, off otherwise. It is how a machine that keeps running ({@see SignalTrack},
 * {@see SignalSpin}, {@see SignalSwitch}) starts once the scene says it is repaired.
 *
 * Written every update by {@see \PHPolygon\System\StagedSceneSystem}, the SOLE WRITER of that
 * channel. Several channels of one machine use one entity each, with {@see $source} naming the
 * entity that holds the signals.
 */
#[Serializable]
#[Category('Staging')]
class StagedSignal extends AbstractComponent
{
    #[Property]
    public string $key = '';

    #[Property]
    public string $channel = 'run';

    /** Entity holding the {@see Signals}; null = this entity, or its nearest ancestor that has them. */
    #[Property]
    #[EntityRef]
    public ?int $source = null;

    public function __construct(string $key = '', string $channel = 'run', ?int $source = null)
    {
        $this->key = $key;
        $this->channel = $channel;
        $this->source = $source;
    }
}
