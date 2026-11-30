<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * A part of a scene that exists in one of two states, derived from the game's progress: a repaired
 * bridge deck, the barrier it replaces, a status lamp, one frame of a counter. Driven by
 * {@see \PHPolygon\System\StagedSceneSystem}, the SOLE WRITER of this entity's
 * `MeshRenderer::$visible` and (unless {@see $switchCollider} is off) of `isTrigger` of its
 * `BoxCollider3D` / `MeshCollider3D`. Only this entity is written, not its children.
 * Do not put a {@see SignalSwitch} on the same entity: that would be a second writer.
 *
 * The part is ON when {@see $key} is reached (if set) AND at least {@see $minCount} of
 * {@see $countKeys} are reached. It is shown while ON equals {@see $shownWhenOn}: shown means
 * visible and solid, otherwise invisible and passable. A key counts as reached from the start of
 * its demonstration; for a {@see $late} part only once that demonstration has ended.
 *
 * {@see $onAt} / {@see $offAt} give the part its own place on the demonstration of {@see $key}:
 * while that demonstration runs, the part is ON only from onAt (null = from the start) until
 * offAt (exclusive, null = to the end). A part with an offAt is OFF once settled, one without is
 * ON. {@see $settledShown} overrides the settled look. A late part ignores the window.
 */
#[Serializable]
#[Category('Staging')]
class StagedPart extends AbstractComponent
{
    /** Progress key that must be reached ('' = none). The window below runs on its demonstration. */
    #[Property]
    public string $key = '';

    #[Property]
    public bool $shownWhenOn = true;

    /** @var list<string> keys counted for {@see $minCount} */
    #[Property]
    public array $countKeys = [];

    /** How many of {@see $countKeys} must be reached (0 = no count condition). */
    #[Property]
    public int $minCount = 0;

    /** Changes only when the demonstration has ended (status lamps, flags). */
    #[Property]
    public bool $late = false;

    /**
     * Parts with the same non-empty group switch in the same tick or not at all. Group names are
     * global to the world: give every area its own prefix.
     */
    #[Property]
    public string $group = '';

    /** Seconds into the demonstration of {@see $key} at which the part turns ON. */
    #[Property]
    public ?float $onAt = null;

    /** Seconds into the demonstration of {@see $key} at which the part turns OFF again. */
    #[Property]
    public ?float $offAt = null;

    /** Whether the part is shown once {@see $key} is settled; null = by the rule above. */
    #[Property]
    public ?bool $settledShown = null;

    /** Whether the entity's colliders follow the visibility. Off for a part that keeps a real trigger volume. */
    #[Property]
    public bool $switchCollider = true;

    /** Id of a {@see \PHPolygon\Staging\StagedDriver} that may compute this part's visibility ('' = none). */
    #[Property]
    public string $driver = '';

    /** Free data for the driver (an index, a role); the engine gives it no meaning. */
    #[Property]
    public string $tag = '';

    /** @param list<string> $countKeys */
    public function __construct(
        string $key = '',
        bool $shownWhenOn = true,
        array $countKeys = [],
        int $minCount = 0,
        bool $late = false,
        string $group = '',
        ?float $onAt = null,
        ?float $offAt = null,
        ?bool $settledShown = null,
        bool $switchCollider = true,
        string $driver = '',
        string $tag = '',
    ) {
        $this->key = $key;
        $this->shownWhenOn = $shownWhenOn;
        $this->countKeys = $countKeys;
        $this->minCount = $minCount;
        $this->late = $late;
        $this->group = $group;
        $this->onAt = $onAt;
        $this->offAt = $offAt;
        $this->settledShown = $settledShown;
        $this->switchCollider = $switchCollider;
        $this->driver = $driver;
        $this->tag = $tag;
    }
}
