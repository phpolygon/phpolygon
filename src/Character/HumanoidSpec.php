<?php

declare(strict_types=1);

namespace PHPolygon\Character;

/**
 * Everything that defines one humanoid look and rig. One spec per mesh-id prefix:
 * the part meshes are shared by every figure (instancing), and
 * {@see \PHPolygon\Geometry\MeshRegistry} is global.
 *
 * A naked spec ({@see asNaked()}) and a coarser {@see HumanoidDetail} change the kit's
 * geometry, so they carry their own mesh ids ({@see HumanoidKit::idPrefix()}) and
 * can live next to the default under one prefix.
 */
final readonly class HumanoidSpec
{
    /**
     * @param bool $naked the body without garments: no shirt, trousers or shoes. The same parts, but bare
     *        skin all over (roles {@see FigurePart::SKIN}) and a bare foot; use with {@see BodyProfiles::nude()}
     *        so clothes of another module fit over the body.
     */
    public function __construct(
        public BodyDimensions $body = new BodyDimensions(),
        public BodyProfiles $profiles = new BodyProfiles(),
        public HeadSpec $head = new HeadSpec(),
        public HairSpec $hair = new HairSpec(),
        public FaceSpec $face = new FaceSpec(),
        public Stance $stance = new Stance(),
        public bool $naked = false,
        public HumanoidDetail $detail = new HumanoidDetail(),
    ) {}

    /** This look as a naked body: the profiles become {@see BodyProfiles::nude()}, everything else stays. */
    public function asNaked(): self
    {
        return new self($this->body, BodyProfiles::nude($this->profiles), $this->head, $this->hair, $this->face, $this->stance, true, $this->detail);
    }

    public function withDetail(HumanoidDetail $detail): self
    {
        return new self($this->body, $this->profiles, $this->head, $this->hair, $this->face, $this->stance, $this->naked, $detail);
    }
}
