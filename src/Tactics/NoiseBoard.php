<?php

declare(strict_types=1);

namespace PHPolygon\Tactics;

use PHPolygon\Component\Team;
use PHPolygon\Math\Vec3;

/**
 * Where the game puts the noises of a tick; {@see \PHPolygon\System\AwarenessSystem} takes them all on its next
 * update. One board belongs to one listening system.
 */
final class NoiseBoard
{
    /** @var list<Noise> */
    private array $noises = [];

    public function emit(Vec3 $position, float $radius, float $strength = 1.0, ?Team $team = null): void
    {
        $this->noises[] = new Noise($position, $radius, $strength, $team);
    }

    /** @return list<Noise> everything since the last call */
    public function take(): array
    {
        $noises = $this->noises;
        $this->noises = [];

        return $noises;
    }
}
