<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Math\Vec3;

/** A prop of the game that rides the torso of a first-person body (a pack, a badge). */
final readonly class TorsoAttachment
{
    public function __construct(
        /** Entity name suffix: "<prefix>_<name>". */
        public string $name,
        public string $meshId,
        public string $materialId,
        /** Centre relative to the torso centre, body frame (facing -Z, so +Z is the back). */
        public Vec3 $offset,
        public bool $hideInFirstPerson = true,
    ) {}
}
