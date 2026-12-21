<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Geometry\EllipseLoftMesh;
use PHPolygon\Geometry\Hand\HandMesh;
use PHPolygon\Geometry\Hand\HandShape;
use PHPolygon\Geometry\LatheMesh;
use PHPolygon\Geometry\LoftRing;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Geometry\SphereMesh;
use PHPolygon\Geometry\SweepMesh;
use PHPolygon\Geometry\TubeLoftMesh;
use PHPolygon\Geometry\TubeStation;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec2;
use PHPolygon\Math\Vec3;

/**
 * The shared body-part meshes of a humanoid figure, built from a {@see HumanoidSpec}.
 *
 * Every part has a stable id `<prefix>_<part>` ({@see ids()}) that all figures share,
 * so they batch into one instanced draw per part and an authored
 * `<id>.mesh.json` registered before the figures are built replaces the
 * procedural default ({@see id()} never overwrites a registered mesh).
 *
 * The socket contract an authored part has to keep ({@see SocketContract}):
 *  - limb segments have their origin at the TOP JOINT and hang down to -length;
 *  - body masses (torso, pelvis, neck, head, hand, foot) are centred on their
 *    origin and placed by pivot;
 *  - head-frame parts (hair, face, cap) share the head's origin and front.
 *
 * The kit faces its local +Z. Sided parts exist as `<part>_l` / `<part>_r`, the
 * figure's OWN left / right: its left is +X, so side -1 (-X) is the figure's
 * right. A left part is the mirror of the right one.
 */
final class HumanoidKit
{
    public const string TORSO = 'torso';
    public const string PELVIS = 'pelvis';
    public const string NECK = 'neck';
    public const string HEAD = 'head';
    public const string HAIR = 'hair';
    public const string DELTOID = 'deltoid';
    public const string UPPER_ARM = 'upperarm';
    public const string FOREARM = 'forearm';
    public const string HAND = 'hand';
    public const string THIGH = 'thigh';
    public const string CALF = 'calf';
    public const string FOOT = 'foot';
    public const string EYE = 'eye';
    public const string PUPIL = 'pupil';
    public const string EYE_GLINT = 'eye_glint';
    public const string BROW = 'brow';
    public const string NOSE = 'nose';
    public const string MOUTH = 'mouth';
    public const string CAP = 'cap';

    /** Built-in parts in build order; sided parts with their side suffix. */
    public const array PARTS = [
        self::TORSO, self::PELVIS, self::NECK, self::HEAD, self::HAIR,
        'deltoid_l', 'deltoid_r', self::UPPER_ARM, self::FOREARM, 'hand_l', 'hand_r',
        'thigh_l', 'thigh_r', 'calf_l', 'calf_r', 'foot_l', 'foot_r',
        self::EYE, self::PUPIL, self::EYE_GLINT, self::BROW, self::NOSE, self::MOUTH, self::CAP,
    ];

    /** Parts that exist once per side. */
    public const array SIDED = [self::DELTOID, self::HAND, self::THIGH, self::CALF, self::FOOT];

    /** Parts in the head frame: same position and turn as the head. */
    public const array HEAD_FRAME = [
        self::HAIR, self::EYE, self::PUPIL, self::EYE_GLINT, self::BROW, self::NOSE, self::MOUTH, self::CAP,
    ];

    /** Limb segments: their Y axis is joint-critical. */
    public const array LIMBS = [self::UPPER_ARM, self::FOREARM, 'thigh_l', 'thigh_r', 'calf_l', 'calf_r'];

    /** @var array<string, \Closure(HumanoidSpec): MeshData> parts added or replaced by the game */
    private array $custom = [];

    /** Building the seamless hand skin takes seconds and is pure: kept per kit. */
    private ?MeshData $handCache = null;

    public function __construct(
        public readonly HumanoidSpec $spec = new HumanoidSpec(),
        public readonly string $prefix = 'char',
    ) {}

    /**
     * A copy of the kit with a part added (listed after the built-in ones) or a
     * built-in part replaced. Overriding `<part>_r` also changes the mirrored left.
     *
     * @param \Closure(HumanoidSpec): MeshData $generator
     */
    public function withPart(string $part, \Closure $generator): self
    {
        $kit = clone $this;
        $kit->custom[$part] = $generator;
        $kit->handCache = null;

        return $kit;
    }

    /** @return list<string> part names, built-ins first, then added ones */
    public function parts(): array
    {
        return array_values(array_unique([...self::PARTS, ...array_keys($this->custom)]));
    }

    /** @return list<string> mesh ids in build order */
    public function ids(): array
    {
        return array_map($this->meshId(...), $this->parts());
    }

    /**
     * The id prefix of this kit's meshes: the prefix, extended for what changes the geometry of the default kit
     * (`_nude` for a naked body, the detail tag of a coarser level), so those kits never collide with the
     * default one in the global mesh registry. The default kit keeps its plain prefix.
     */
    public function idPrefix(): string
    {
        $detail = $this->spec->detail->tag();

        return $this->prefix . ($this->spec->naked ? '_nude' : '') . ($detail === '' ? '' : '_' . $detail);
    }

    /** The mesh id of a part. Registers nothing. */
    public function meshId(string $part): string
    {
        return "{$this->idPrefix()}_{$part}";
    }

    /** The part name behind a mesh id of this kit. */
    public function partOf(string $id): string
    {
        $head = "{$this->idPrefix()}_";
        $part = str_starts_with($id, $head) ? substr($id, strlen($head)) : '';
        if (!in_array($part, $this->parts(), true)) {
            throw new \InvalidArgumentException("Unknown character part '{$id}'");
        }

        return $part;
    }

    /** The mesh id of a part, registering the procedural default only if nothing claimed the id. */
    public function id(string $part): string
    {
        $id = $this->meshId($part);
        if (!MeshRegistry::has($id)) {
            MeshRegistry::register($id, $this->generate($id));
        }

        return $id;
    }

    /**
     * Every part mesh of the kit as {@see PackedMeshData::pack()} strings by id, for
     * {@see HumanoidLayout::mergeRequestPacked()}: a registered (authored) mesh wins, the rest is generated; nothing
     * is registered. Build it once on the main thread (the hand takes seconds) and hand the strings to workers.
     *
     * @return array<string, string>
     */
    public function packedMeshes(): array
    {
        $out = [];
        foreach ($this->ids() as $id) {
            $mesh = MeshRegistry::get($id) ?? $this->generate($id);
            $out[$id] = PackedMeshData::fromMeshData($mesh->withoutUnusedTail())->pack();
        }

        return $out;
    }

    /** Part name of a sided part: $side < 0 = at -X (the figure's right), else at +X (its left). */
    public static function sidedPart(string $part, int $side): string
    {
        if (!in_array($part, self::SIDED, true)) {
            throw new \InvalidArgumentException("'{$part}' is not a sided character part");
        }

        return $part . ($side < 0 ? '_r' : '_l');
    }

    /** {@see id()} of a sided part. */
    public function sided(string $part, int $side): string
    {
        return $this->id(self::sidedPart($part, $side));
    }

    /**
     * The procedural default of a part, ignoring the registry (and so any
     * authored override).
     *
     * @throws \InvalidArgumentException on an unknown id.
     */
    public function generate(string $id): MeshData
    {
        $part = $this->partOf($id);
        if (isset($this->custom[$part])) {
            return ($this->custom[$part])($this->spec);
        }
        // Every built-in left part is the mirror of its right one.
        if (str_ends_with($part, '_l') && in_array(substr($part, 0, -2), self::SIDED, true)) {
            return $this->generate($this->meshId(substr($part, 0, -2) . '_r'))->mirrored(0);
        }

        $p = $this->spec->profiles;
        $head = $this->spec->head;
        $face = $this->spec->face;
        $seg = $this->spec->detail->segments(...);

        return match ($part) {
            self::TORSO => self::loft($p->torso, $seg(28), 0.004, 0.006, 3),
            self::PELVIS => self::loft($p->pelvis, $seg(24), 0.012, 0.014, 3),
            self::NECK => self::loft($p->neck, $seg(18), 0.010, 0.010, 3),
            self::HEAD => self::squashZ(LatheMesh::generate($this->headProfile(), $seg($head->segments)), $head->depth),
            self::HAIR => $this->hairShell(),
            'hand_r' => $this->handMesh(),
            'foot_r' => $this->spec->naked ? $this->bareFootMesh() : $this->shoeMesh(),
            'deltoid_r' => self::loft($p->deltoid, $seg(16), 0.008, 0.012, 3),
            // Thigh and calf keep the socket: joint at y = 0, the next joint at
            // y = -length, round ends so the segments overlap at the joints.
            'thigh_r' => self::loft($p->thigh, $seg(20), 0.052, 0.040),
            'calf_r' => self::loft($p->calf, $seg(20), 0.050, 0.004),
            self::CAP => $this->capMesh(),
            self::EYE => $this->eyePair(self::ellipsoid($face->eyeRadii[0], $face->eyeRadii[1], $face->eyeRadii[2], 8, 14), $face->eyeLift),
            self::PUPIL => $this->eyePair(self::ellipsoid($face->pupilRadii[0], $face->pupilRadii[1], $face->pupilRadii[2], 6, 12), $face->pupilLift, $face->pupilInward, $face->pupilRise),
            // Both catch-lights sit on the SAME side of their pupil (one light).
            self::EYE_GLINT => $this->eyePair(self::ellipsoid($face->glintRadius, $face->glintRadius, $face->glintRadius * $face->glintFlatness, 4, 8), $face->glintLift, $face->glintShiftX, $face->glintShiftY, false),
            self::BROW => $this->browPair(),
            self::NOSE => $this->noseMesh(),
            self::MOUTH => $this->mouthMesh(),
            self::UPPER_ARM => self::loft($p->upperArm, $seg(16), 0.010, 0.006),
            self::FOREARM => self::loft($p->forearm, $seg(16), 0.030, 0.006, 3),
            default => throw new \InvalidArgumentException("Unknown character part '{$id}'"),
        };
    }

    /** @return list<Vec2> */
    private function headProfile(): array
    {
        // Pole-dense (cosine) spacing keeps the round crown and the chin smooth.
        $head = $this->spec->head;
        $hh = $head->height / 2.0;
        $steps = $head->profileSteps;
        $profile = [];
        for ($i = 0; $i <= $steps; $i++) {
            $y = -$hh * cos(M_PI * $i / $steps);
            $profile[] = new Vec2($i === 0 || $i === $steps ? 0.0 : $head->radiusAt($y), $y);
        }

        return $profile;
    }

    /**
     * A point on the head surface (head frame, front half) and its outward normal.
     *
     * @return array{0: Vec3, 1: Vec3}
     */
    private function headSurface(float $x, float $y): array
    {
        $head = $this->spec->head;
        $d = $head->depth;
        $r = $head->radiusAt($y);
        $x = max(-$r * 0.98, min($r * 0.98, $x));
        $z = $d * sqrt(max(0.0, $r * $r - $x * $x));
        $e = 1e-4;
        $dr = ($head->radiusAt($y + $e) - $head->radiusAt($y - $e)) / (2.0 * $e);
        // Gradient of x^2 + (z/d)^2 - r(y)^2.
        $n = (new Vec3($x, -$r * $dr, $z / ($d * $d)))->normalize();

        return [new Vec3($x, $y, $z), $n];
    }

    /**
     * Move a part built in its own local frame (+Z = out of the skin) onto the
     * head at ($x, $y), $lift along the normal. A proper rotation - winding is kept.
     */
    private function onHead(MeshData $mesh, float $x, float $y, float $lift): MeshData
    {
        [$p, $n] = $this->headSurface($x, $y);
        $up = new Vec3(0.0, 1.0, 0.0);
        $ay = $up->sub($n->mul($n->dot($up)))->normalize();
        $ax = $ay->cross($n);
        $o = $p->add($n->mul($lift));

        $v = $mesh->vertices;
        $nn = $mesh->normals;
        for ($i = 0, $c = count($v); $i < $c; $i += 3) {
            [$lx, $ly, $lz] = [$v[$i], $v[$i + 1], $v[$i + 2]];
            $v[$i] = $o->x + $ax->x * $lx + $ay->x * $ly + $n->x * $lz;
            $v[$i + 1] = $o->y + $ax->y * $lx + $ay->y * $ly + $n->y * $lz;
            $v[$i + 2] = $o->z + $ax->z * $lx + $ay->z * $ly + $n->z * $lz;
            [$nx, $ny, $nz] = [$nn[$i], $nn[$i + 1], $nn[$i + 2]];
            $nn[$i] = $ax->x * $nx + $ay->x * $ny + $n->x * $nz;
            $nn[$i + 1] = $ax->y * $nx + $ay->y * $ny + $n->y * $nz;
            $nn[$i + 2] = $ax->z * $nx + $ay->z * $ny + $n->z * $nz;
        }

        return new MeshData($v, $nn, $mesh->uvs, $mesh->indices);
    }

    private static function offset(MeshData $mesh, float $dx, float $dy, float $dz): MeshData
    {
        $v = $mesh->vertices;
        for ($i = 0, $c = count($v); $i < $c; $i += 3) {
            $v[$i] += $dx;
            $v[$i + 1] += $dy;
            $v[$i + 2] += $dz;
        }

        return new MeshData($v, $mesh->normals, $mesh->uvs, $mesh->indices);
    }

    /** An ellipsoid with semi-axes (rx, ry, rz) and inverse-transpose normals. */
    private static function ellipsoid(float $rx, float $ry, float $rz, int $stacks, int $slices): MeshData
    {
        $m = SphereMesh::generate(1.0, $stacks, $slices);
        $v = $m->vertices;
        $n = $m->normals;
        for ($i = 0, $c = count($v); $i < $c; $i += 3) {
            $v[$i] *= $rx;
            $v[$i + 1] *= $ry;
            $v[$i + 2] *= $rz;
            $nx = $n[$i] / $rx;
            $ny = $n[$i + 1] / $ry;
            $nz = $n[$i + 2] / $rz;
            $len = sqrt($nx * $nx + $ny * $ny + $nz * $nz);
            if ($len > 1e-12) {
                [$n[$i], $n[$i + 1], $n[$i + 2]] = [$nx / $len, $ny / $len, $nz / $len];
            }
        }

        return new MeshData($v, $n, $m->uvs, $m->indices);
    }

    /**
     * One eye-local mesh placed on both eyes. ($dx, $dy) shifts it inside the eye:
     * toward the nose when $towardNose, else the same way on both sides.
     */
    private function eyePair(MeshData $local, float $lift, float $dx = 0.0, float $dy = 0.0, bool $towardNose = true): MeshData
    {
        $face = $this->spec->face;
        $eyes = [];
        foreach ([-1.0, 1.0] as $side) {
            $sx = $towardNose ? -$side * $dx : $dx;
            $eyes[] = $this->onHead(self::offset($local, $sx, $dy, 0.0), $side * $face->eyeX, $face->eyeY, $lift);
        }

        return MeshData::merge(...$eyes);
    }

    /** Both brows: a round bar following the forehead, gently arched. */
    private function browPair(): MeshData
    {
        $face = $this->spec->face;
        $brows = [];
        foreach ([-1.0, 1.0] as $side) {
            $path = [];
            $steps = 8;
            for ($i = 0; $i <= $steps; $i++) {
                $t = $i / $steps;
                $x = $side * ($face->browInnerX + ($face->browOuterX - $face->browInnerX) * $t);
                $y = $face->browY + $face->browArch * sin(M_PI * $t) - $face->browFall * $t;
                [$p, $n] = $this->headSurface($x, $y);
                $path[] = $p->add($n->mul($face->browLift));
            }
            $brows[] = SweepMesh::tube($face->browRadius, 8, $path);
        }

        return MeshData::merge(...$brows);
    }

    /** A teardrop revolved about Y, sheared into a gentle wedge and half sunk into the face. */
    private function noseMesh(): MeshData
    {
        $face = $this->spec->face;
        $h = $face->noseHalfHeight;
        $profile = [
            new Vec2(0.0, -$h),
            new Vec2($face->noseRadii[0], -$h + $face->noseInset),
            new Vec2($face->noseRadii[1], -$face->noseBandY),
            new Vec2($face->noseRadii[2], $face->noseBandY),
            new Vec2($face->noseRadii[3], $h - $face->noseInset),
            new Vec2(0.0, $h),
        ];
        $m = LatheMesh::generate($profile, 12);
        $v = $m->vertices;
        $n = $m->normals;
        for ($i = 0, $c = count($v); $i < $c; $i += 3) {
            if ($v[$i + 2] > 0.0) {
                $k = 1.0 + $face->noseWedge * (($h - $v[$i + 1]) / (2.0 * $h));
                $v[$i + 2] *= $k;
                $n[$i + 2] /= $k;
                $len = sqrt($n[$i] ** 2 + $n[$i + 1] ** 2 + $n[$i + 2] ** 2);
                if ($len > 1e-12) {
                    [$n[$i], $n[$i + 1], $n[$i + 2]] = [$n[$i] / $len, $n[$i + 1] / $len, $n[$i + 2] / $len];
                }
            }
        }

        return $this->onHead(new MeshData($v, $n, $m->uvs, $m->indices), 0.0, $face->noseY, $face->noseLift);
    }

    /** A thin round line across the lower face, corners turned up a little. */
    private function mouthMesh(): MeshData
    {
        $face = $this->spec->face;
        $path = [];
        $steps = 10;
        for ($i = 0; $i <= $steps; $i++) {
            $u = -1.0 + 2.0 * $i / $steps;
            [$p, $n] = $this->headSurface($u * $face->mouthHalfWidth, $face->mouthY + $face->mouthCurve * $u * $u);
            $path[] = $p->add($n->mul($face->mouthLift));
        }

        return SweepMesh::tube($face->mouthRadius, 8, $path);
    }

    /**
     * A shell over the scalp from the crown down to the hairline, with a lip turning
     * in under its edge. Azimuth from the front (+Z) round through +X, wound like
     * {@see LatheMesh}.
     */
    private function hairShell(): MeshData
    {
        $head = $this->spec->head;
        $hair = $this->spec->hair;
        $hh = $head->height / 2.0;
        $t = $hair->thickness;
        $r0 = $head->width / 2.0;
        $depth = ($r0 * $head->depth + $t) / ($r0 + $t);
        $segments = $this->spec->detail->segments($hair->segments);
        $rings = $hair->rings;
        $top = $hh + $t;

        $shell = static function (float $y, float $phi, float $grow) use ($head, $hh, $top, $r0, $depth): Vec3 {
            $r = $head->radiusAt($y * $hh / $top) * ($r0 + $grow) / $r0;
            return new Vec3($r * sin($phi), $y, $r * cos($phi) * $depth);
        };

        $grid = [];
        for ($j = 0; $j < $segments; $j++) {
            $phi = 2.0 * M_PI * $j / $segments;
            $front = (1.0 + cos($phi)) / 2.0;
            $line = $hair->hairlineBack + ($hair->hairlineFront - $hair->hairlineBack) * $front
                - $hair->sideSweep * sin($phi) * $front * $front;
            $column = [];
            for ($i = 0; $i <= $rings; $i++) {
                // Crown-dense spacing; the shell thins toward its edge.
                $s = 1.0 - cos(M_PI_2 * $i / $rings);
                $column[] = $shell($top - ($top - $line) * $s, $phi, $t * (1.0 - $hair->edgeTaper * $s * $s));
            }
            // The lip: under the edge, tucked into the scalp.
            $column[] = $shell($line, $phi, -$hair->lipTuck);
            $grid[] = $column;
        }

        return self::gridMesh($grid);
    }

    /**
     * Loft a ring table (top to bottom, see {@see BodyProfiles}).
     *
     * @param list<list<float>> $rings
     */
    private static function loft(array $rings, int $segments, float $capTop, float $capBottom, int $capSteps = 4): MeshData
    {
        $sections = [];
        foreach (array_reverse($rings) as $r) {
            $sections[] = count($r) >= 7
                ? new LoftRing($r[0], $r[1], $r[2], $r[3], $r[4], $r[5], $r[6])
                : new LoftRing($r[0], $r[1], $r[1], $r[2], $r[3], 0.0, $r[4]);
        }

        return EllipseLoftMesh::generate($sections, $segments, $capBottom, $capTop, $capSteps);
    }

    /** Apply a rotation + offset to a mesh (positions and normals). */
    private static function transform(MeshData $mesh, Quaternion $q, Vec3 $offset): MeshData
    {
        $v = $mesh->vertices;
        $n = $mesh->normals;
        for ($i = 0, $c = count($v); $i < $c; $i += 3) {
            $p = $q->rotateVec3(new Vec3($v[$i], $v[$i + 1], $v[$i + 2]))->add($offset);
            [$v[$i], $v[$i + 1], $v[$i + 2]] = [$p->x, $p->y, $p->z];
            $nn = $q->rotateVec3(new Vec3($n[$i], $n[$i + 1], $n[$i + 2]));
            [$n[$i], $n[$i + 1], $n[$i + 2]] = [$nn->x, $nn->y, $nn->z];
        }

        return new MeshData($v, $n, $mesh->uvs, $mesh->indices);
    }

    /**
     * The RIGHT hand, hanging relaxed: the engine hand, turned so the palm faces
     * partly backward, its wrist {@see BodyDimensions::handDrop()} above the centre.
     */
    private function handMesh(): MeshData
    {
        if ($this->handCache !== null) {
            return $this->handCache;
        }
        $p = $this->spec->profiles;
        $up = new Vec3(0.0, 1.0, 0.0);
        $cuff = array_map(
            static fn (array $r): TubeStation => new TubeStation(new Vec3(0.0, $r[0], 0.0), $r[2], $r[2], $r[1], $r[1]),
            $p->handCuff,
        );
        // The forearm does not turn with the palm: roll the cuff back.
        $forearmX = Quaternion::fromAxisAngle($up, -$p->handPronation)->rotateVec3(new Vec3(1.0, 0.0, 0.0));

        return $this->handCache = self::transform(
            HandMesh::generate(HandShape::relaxed($p->handLength, $p->handThickness)->withCuff($cuff, $forearmX), $this->spec->detail->handTriangles ?? $p->handTriangles),
            Quaternion::fromAxisAngle($up, $p->handPronation),
            new Vec3(0.0, $this->spec->body->handDrop(), 0.0),
        );
    }

    /**
     * The RIGHT shoe, toe toward +Z, inner side +X, sole plane at -footHeight/2:
     * a lace-up with a rounded toe, a collar under the trouser hem and a flat sole.
     * Its outline is fixed; a different shoe comes in through {@see withPart()}.
     */
    private function shoeMesh(): MeshData
    {
        $s = -$this->spec->body->footHeight / 2.0;
        $up = new Vec3(0.0, 1.0, 0.0);
        $detail = $this->spec->detail;
        $upper = self::shoeStations($s, 0.18, [
            [0.130, 0.029, 0.027, 0.014, 0.046, 0.006],
            [0.108, 0.045, 0.043, 0.012, 0.059, 0.005],
            [0.068, 0.051, 0.052, 0.012, 0.067, 0.002],
            [0.020, 0.047, 0.050, 0.012, 0.080, -0.002],
            [-0.028, 0.047, 0.049, 0.012, 0.100, -0.001],
            [-0.064, 0.050, 0.050, 0.012, 0.108, 0.000],
            [-0.100, 0.048, 0.048, 0.012, 0.102, 0.000],
            [-0.126, 0.039, 0.039, 0.014, 0.084, 0.000],
        ]);
        $sole = self::shoeStations($s, 0.62, [
            [0.133, 0.032, 0.030, 0.003, 0.019, 0.006],
            [0.110, 0.049, 0.047, 0.000, 0.018, 0.005],
            [0.068, 0.055, 0.056, 0.000, 0.018, 0.002],
            [0.012, 0.047, 0.054, 0.000, 0.018, -0.002],
            [-0.058, 0.052, 0.053, 0.000, 0.024, 0.000],
            [-0.108, 0.051, 0.051, 0.000, 0.024, 0.000],
            [-0.132, 0.040, 0.040, 0.000, 0.024, 0.000],
        ]);
        $parts = [
            TubeLoftMesh::generate($upper, $up, $detail->segments(16), 0.012, 0.012, 3),
            TubeLoftMesh::generate($sole, $up, $detail->segments(16), 0.006, 0.006, 2),
        ];
        // Three lace bars across the instep (a coarse level leaves them out).
        foreach ($detail->segments > 0.5 ? [[0.052, 0.0715], [0.030, 0.0785], [0.008, 0.0865]] : [] as [$z, $y]) {
            $stations = [];
            foreach ([[-0.024, -0.011], [-0.013, -0.002], [0.0, 0.000], [0.013, -0.002], [0.024, -0.011]] as [$x, $drop]) {
                $stations[] = TubeStation::ellipse(new Vec3($x, $s + $y + $drop, $z), 0.0045, 0.0032);
            }
            $parts[] = TubeLoftMesh::generate($stations, $up, 6, 0.003, 0.003, 1);
        }

        return MeshData::merge(...$parts);
    }

    /**
     * The RIGHT bare foot of a naked body, same frame and extents as {@see shoeMesh()}: toe toward +Z, inner side
     * +X, sole plane at -footHeight/2. One rounded skin loft (toes, ball, arch, instep, ankle, heel), no laces and
     * no sole; its ankle end runs up into the calf.
     */
    private function bareFootMesh(): MeshData
    {
        $s = -$this->spec->body->footHeight / 2.0;
        $stations = self::shoeStations($s, 0.3, [
            [0.128, 0.018, 0.017, 0.000, 0.018, 0.004],
            [0.108, 0.034, 0.032, 0.000, 0.030, 0.004],
            [0.075, 0.047, 0.047, 0.000, 0.040, 0.002],
            [0.030, 0.043, 0.046, 0.000, 0.052, 0.000],
            [-0.020, 0.040, 0.044, 0.000, 0.072, -0.001],
            [-0.065, 0.038, 0.040, 0.000, 0.090, 0.000],
            [-0.100, 0.036, 0.037, 0.000, 0.070, 0.000],
            [-0.126, 0.028, 0.028, 0.000, 0.040, 0.000],
        ]);

        return TubeLoftMesh::generate($stations, new Vec3(0.0, 1.0, 0.0), $this->spec->detail->segments(16), 0.010, 0.010, 3);
    }

    /**
     * @param list<array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}> $rows
     *        [z (toe to heel), inner half-width, outer half-width, bottom, top (above the sole plane), x-centre]
     * @return list<TubeStation>
     */
    private static function shoeStations(float $s, float $boxiness, array $rows): array
    {
        $stations = [];
        foreach ($rows as $r) {
            $stations[] = new TubeStation(
                new Vec3($r[5], $s + ($r[3] + $r[4]) / 2.0, $r[0]),
                $r[1],
                $r[2],
                ($r[4] - $r[3]) / 2.0,
                ($r[4] - $r[3]) / 2.0,
                $boxiness,
            );
        }

        return $stations;
    }

    /** A peaked cap over the hair: a crown and a visor tilted down over the brow. */
    private function capMesh(): MeshData
    {
        $head = $this->spec->head;
        $crown = self::loft($head->capRings, $this->spec->detail->segments($head->capSegments), $head->capTopBulge, 0.0, 2);
        $visor = self::transform(
            self::ellipsoid($head->capVisorRadii[0], $head->capVisorRadii[1], $head->capVisorRadii[2], 4, 16),
            Quaternion::fromAxisAngle(new Vec3(1.0, 0.0, 0.0), $head->capVisorTilt),
            new Vec3(0.0, $head->capVisorY, $head->capVisorZ),
        );

        return MeshData::merge($crown, $visor);
    }

    /**
     * Smooth mesh over a closed grid: $grid[$j][$i] = column j (around), row i
     * (down). Area-weighted normals, wound like {@see LatheMesh}.
     *
     * @param list<list<Vec3>> $grid
     */
    private static function gridMesh(array $grid): MeshData
    {
        $cols = count($grid);
        $rows = count($grid[0] ?? []);
        $vertices = [];
        $uvs = [];
        foreach ($grid as $j => $column) {
            foreach ($column as $i => $p) {
                array_push($vertices, $p->x, $p->y, $p->z);
                array_push($uvs, $j / $cols, $i / max(1, $rows - 1));
            }
        }
        $indices = [];
        for ($j = 0; $j < $cols; $j++) {
            $jn = ($j + 1) % $cols;
            for ($i = 0; $i < $rows - 1; $i++) {
                $a = $j * $rows + $i;
                $b = $jn * $rows + $i;
                $c = $jn * $rows + $i + 1;
                $d = $j * $rows + $i + 1;
                array_push($indices, $a, $b, $c, $a, $c, $d);
            }
        }

        $normals = array_fill(0, count($vertices), 0.0);
        for ($k = 0, $n = count($indices); $k < $n; $k += 3) {
            [$ia, $ib, $ic] = [$indices[$k] * 3, $indices[$k + 1] * 3, $indices[$k + 2] * 3];
            $ux = $vertices[$ib] - $vertices[$ia];
            $uy = $vertices[$ib + 1] - $vertices[$ia + 1];
            $uz = $vertices[$ib + 2] - $vertices[$ia + 2];
            $wx = $vertices[$ic] - $vertices[$ia];
            $wy = $vertices[$ic + 1] - $vertices[$ia + 1];
            $wz = $vertices[$ic + 2] - $vertices[$ia + 2];
            // (b-a)x(c-a) points INTO the LatheMesh winding - negate for outward.
            $fx = -($uy * $wz - $uz * $wy);
            $fy = -($uz * $wx - $ux * $wz);
            $fz = -($ux * $wy - $uy * $wx);
            foreach ([$ia, $ib, $ic] as $o) {
                $normals[$o] += $fx;
                $normals[$o + 1] += $fy;
                $normals[$o + 2] += $fz;
            }
        }
        for ($o = 0, $n = count($normals); $o < $n; $o += 3) {
            $len = sqrt($normals[$o] ** 2 + $normals[$o + 1] ** 2 + $normals[$o + 2] ** 2);
            if ($len > 1e-12) {
                $normals[$o] /= $len;
                $normals[$o + 1] /= $len;
                $normals[$o + 2] /= $len;
            }
        }

        return new MeshData($vertices, $normals, $uvs, $indices);
    }

    /** Squash a revolved mesh in Z, fixing normals with the inverse-transpose rule. */
    private static function squashZ(MeshData $mesh, float $ratio): MeshData
    {
        $ratio = max(1e-4, $ratio);
        $v = $mesh->vertices;
        $n = $mesh->normals;
        $count = count($v);
        for ($i = 2; $i < $count; $i += 3) {
            $v[$i] *= $ratio;
            $n[$i] /= $ratio;
            $nx = $n[$i - 2];
            $ny = $n[$i - 1];
            $nz = $n[$i];
            $len = sqrt($nx * $nx + $ny * $ny + $nz * $nz);
            if ($len > 1e-9) {
                $n[$i - 2] = $nx / $len;
                $n[$i - 1] = $ny / $len;
                $n[$i] = $nz / $len;
            }
        }

        return new MeshData($v, $n, $mesh->uvs, $mesh->indices);
    }
}
