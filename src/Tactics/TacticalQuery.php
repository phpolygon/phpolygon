<?php

declare(strict_types=1);

namespace PHPolygon\Tactics;

use PHPolygon\Math\Vec3;

/**
 * One question to the {@see TacticalPlanner}: spots for the members of one squad. Positions are foot positions;
 * observers are eye positions. What the squad knows about the threat is the game's business: pass the last known
 * positions, not the true ones, if the squad should be able to be fooled.
 */
final class TacticalQuery
{
    /**
     * @param list<TacticalMember> $members
     * @param list<Vec3> $threats foot positions; the first is the one planned around
     * @param int $seed all chance comes from it (and the member keys)
     * @param list<Vec3> $observers eyes that must not see anybody appear; empty = the threats' eyes
     * @param list<Vec3> $candidates spots the game authored
     * @param bool $sample also search freely on rings around the threat
     * @param float $flankShare share of the members without a role that go round
     * @param float $ambushShare share of the members without a role that lie in wait
     * @param list<Vec3> $expected foot positions the threat is expected to pass, for ambushes; empty = where it is
     * @param float $preferredDistance distance to the threat that spots are drawn to
     * @param float $spacing least distance between two spots
     * @param float $flankAngle degrees between the squad's approach and a flanking spot, seen from the threat
     */
    public function __construct(
        public readonly array $members,
        public readonly array $threats,
        public readonly int $seed,
        public readonly array $observers = [],
        public readonly array $candidates = [],
        public readonly bool $sample = true,
        public readonly TacticalLimits $limits = new TacticalLimits(),
        public readonly float $flankShare = 0.25,
        public readonly float $ambushShare = 0.0,
        public readonly array $expected = [],
        public readonly float $preferredDistance = 12.0,
        public readonly float $spacing = 2.5,
        public readonly float $flankAngle = 70.0,
        public readonly float $threatEyeHeight = 1.6,
        public readonly float $sampleMin = 3.0,
        public readonly float $sampleMax = 22.0,
        public readonly float $sampleStep = 2.5,
        public readonly float $searchRadius = 14.0,
        public readonly float $searchSpacing = 4.0,
        public readonly float $peekStep = 0.8,
    ) {
        if ($sampleStep <= 0.0) {
            throw new \InvalidArgumentException('TacticalQuery: the sample step is positive.');
        }
    }

    /**
     * Plain values, for a worker thread.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $points = static fn(array $list): array => array_map(static fn(Vec3 $p): array => [$p->x, $p->y, $p->z], $list);
        $data = get_object_vars($this);
        $data['members'] = array_map(
            static fn(TacticalMember $m): array => [$m->key, $m->position->x, $m->position->y, $m->position->z, $m->role?->value],
            $this->members,
        );
        foreach (['threats', 'observers', 'candidates', 'expected'] as $name) {
            $data[$name] = $points($data[$name]);
        }
        $data['limits'] = $this->limits->toArray();

        return $data;
    }

    /** @param array<string, mixed> $data of {@see toArray()} */
    public static function fromArray(array $data): self
    {
        $points = static fn(array $list): array => array_map(static fn(array $p): Vec3 => new Vec3($p[0], $p[1], $p[2]), $list);
        $data['members'] = array_map(
            static fn(array $m): TacticalMember => new TacticalMember(
                $m[0],
                new Vec3($m[1], $m[2], $m[3]),
                $m[4] === null ? null : TacticalRole::from($m[4]),
            ),
            $data['members'],
        );
        foreach (['threats', 'observers', 'candidates', 'expected'] as $name) {
            $data[$name] = $points($data[$name]);
        }
        $data['limits'] = TacticalLimits::fromArray($data['limits']);

        return new self(...$data);
    }
}
