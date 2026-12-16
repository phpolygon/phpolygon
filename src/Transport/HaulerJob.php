<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

use PHPolygon\Math\Vec3;

/**
 * One job of a hauler: the route it drives or walks for a lap and what it does at its stops. Plain data the game builds and
 * hands to {@see \PHPolygon\System\HaulerBrainSystem}; the engine gives the names and roles no meaning except `rest`.
 *
 * A stop is `[distance along the route (m), seconds]`; `$roles` names each one in the same order ('load', 'unload', 'work',
 * ... any word of the game; {@see REST} = the hauler stands down there: breaks, checks of a machine). The route starts and ends
 * on the hauler's home point, so that a lap of one job can be followed by a lap of another without a jump.
 */
final readonly class HaulerJob
{
    /** The role of a stop where the hauler rests (the brain eases the rest pose in, looks around, may chat). */
    public const string REST = 'rest';

    /**
     * @param list<Vec3> $points the route, in the hauler's own space (the brain adds its offset)
     * @param list<array{0: float, 1: float}> $stops [distance, seconds] in route order
     * @param list<string> $roles one role per stop
     * @param float $restSide +1 / -1: which side of the cart (its local +X / -X) a resting figure steps to
     * @param ?Vec3 $lookAt the point a resting hauler faces (a machine it checks); null = looks around
     * @param bool $social a rest of this job pairs with the partner's rest (a break) and the two talk
     * @param array<string, mixed> $data free data of the game (cargo, capacity, ...), never read by the engine
     */
    public function __construct(
        public string $name,
        public array $points,
        public array $stops = [],
        public array $roles = [],
        public float $restSide = 1.0,
        public ?Vec3 $lookAt = null,
        public bool $social = false,
        public array $data = [],
    ) {
        if (count($points) < 2) {
            throw new \InvalidArgumentException("HaulerJob '{$name}' needs at least two route points");
        }
        if (count($roles) !== count($stops)) {
            throw new \InvalidArgumentException("HaulerJob '{$name}' needs one role per stop");
        }
    }

    /** Distance of the first rest stop, null if the job has none. */
    public function restDistance(): ?float
    {
        foreach ($this->roles as $i => $role) {
            if ($role === self::REST) {
                return $this->stops[$i][0];
            }
        }

        return null;
    }

    /** Whether the stop with this index is a rest. */
    public function isRest(?int $stopIndex): bool
    {
        return $stopIndex !== null && ($this->roles[$stopIndex] ?? '') === self::REST;
    }
}
