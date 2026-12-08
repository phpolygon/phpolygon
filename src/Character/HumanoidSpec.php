<?php

declare(strict_types=1);

namespace PHPolygon\Character;

/**
 * Everything that defines one humanoid look and rig. One spec per mesh-id prefix:
 * the part meshes are shared by every figure (instancing), and
 * {@see \PHPolygon\Geometry\MeshRegistry} is global.
 */
final readonly class HumanoidSpec
{
    public function __construct(
        public BodyDimensions $body = new BodyDimensions(),
        public BodyProfiles $profiles = new BodyProfiles(),
        public HeadSpec $head = new HeadSpec(),
        public HairSpec $hair = new HairSpec(),
        public FaceSpec $face = new FaceSpec(),
        public Stance $stance = new Stance(),
    ) {}
}
