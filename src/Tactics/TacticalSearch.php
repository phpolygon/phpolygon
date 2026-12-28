<?php

declare(strict_types=1);

namespace PHPolygon\Tactics;

use PHPolygon\Math\Rng;
use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;

/**
 * The planning itself: a pure function of the grid, the sight boxes and the query. Ambushers are placed first
 * (hardest to satisfy), then flankers, cover and searchers; each takes the best reachable spot that keeps its
 * distance from those already taken. A member for which nothing fits is left out.
 *
 * @internal used through {@see TacticalPlanner}
 */
final class TacticalSearch
{
    /** Directions sampled per ring. */
    private const int DIRECTIONS = 24;

    /** Steps of {@see TacticalQuery::$peekStep} tried to either side for a peek. */
    private const int PEEK_STEPS = 3;

    /** @var list<Vec3> */
    private array $spots = [];

    /** @var list<float> one seeded number per spot, so that equal spots are not always taken in the same order */
    private array $chance = [];

    /** @var list<Vec3> */
    private array $eyes = [];

    /** @var list<Vec3> */
    private array $threatEyes = [];

    /** @var array<int, bool> */
    private array $hiddenFromThreats = [];

    /** @var array<int, bool> */
    private array $hiddenFromObservers = [];

    /** @var array<int, Vec3|null> */
    private array $peeks = [];

    /** The limits without sight: what a spot and its peek have to keep in any case. */
    private readonly TacticalLimits $ground;

    private function __construct(
        private readonly NavGrid $grid,
        private readonly SightBoxes $boxes,
        private readonly TacticalQuery $query,
    ) {
        $this->ground = new TacticalLimits($query->limits->minDistance, $query->limits->maxDistance, $query->limits->excluded);
    }

    /** @return array<string, TacticalSpot> member key => spot */
    public static function plan(NavGrid $grid, SightBoxes $boxes, TacticalQuery $query): array
    {
        if ($query->members === [] || $query->threats === []) {
            return [];
        }
        $search = new self($grid, $boxes, $query);
        $search->gather();

        return $search->assign();
    }

    private function gather(): void
    {
        $query = $this->query;
        foreach ($query->threats as $threat) {
            $this->threatEyes[] = new Vec3($threat->x, $threat->y + $query->threatEyeHeight, $threat->z);
        }
        $this->eyes = $query->observers === [] ? $this->threatEyes : $query->observers;

        $rng = (new Rng($query->seed))->derive('spots');
        $candidates = $query->candidates;
        if ($query->sample) {
            $centre = $query->threats[0];
            $offset = $rng->float() * 2.0 * M_PI / self::DIRECTIONS;
            for ($radius = $query->sampleMin; $radius <= $query->sampleMax; $radius += $query->sampleStep) {
                for ($i = 0; $i < self::DIRECTIONS; $i++) {
                    $angle = $offset + $i * 2.0 * M_PI / self::DIRECTIONS;
                    $candidates[] = new Vec3($centre->x + sin($angle) * $radius, $centre->y, $centre->z + cos($angle) * $radius);
                }
            }
        }
        foreach ($candidates as $spot) {
            // Sight is tested later and only where it matters: it is the expensive part.
            if ($this->grid->isWalkable($spot) && $this->ground->permits($spot, $this->eyes, $this->boxes)) {
                $this->spots[] = $spot;
                $this->chance[] = $rng->float();
            }
        }
    }

    /** @return array<string, TacticalSpot> */
    private function assign(): array
    {
        $members = $this->query->members;
        usort($members, static fn(TacticalMember $a, TacticalMember $b): int => strcmp($a->key, $b->key));

        $free = array_values(array_filter($members, static fn(TacticalMember $m): bool => $m->role === null));
        $free = (new Rng($this->query->seed))->derive('roles')->shuffle($free);
        $ambushers = (int) round(count($free) * $this->query->ambushShare);
        $flankers = (int) round(count($free) * $this->query->flankShare);
        $roles = [];
        foreach ($free as $i => $member) {
            $roles[$member->key] = $i < $ambushers
                ? TacticalRole::Ambush
                : ($i < $ambushers + $flankers ? TacticalRole::Flank : TacticalRole::Cover);
        }
        foreach ($members as $member) {
            if ($member->role !== null) {
                $roles[$member->key] = $member->role;
            }
        }

        $plan = [];
        /** @var list<Vec3> $taken */
        $taken = [];
        $flanks = [];
        $searched = [];
        foreach ([TacticalRole::Ambush, TacticalRole::Flank, TacticalRole::Cover, TacticalRole::Search] as $role) {
            foreach ($members as $member) {
                if ($roles[$member->key] !== $role || isset($plan[$member->key])) {
                    continue;
                }
                $spot = $this->choose($member, $role, $taken, $flanks, $searched);
                if ($spot === null && $member->role === null && $role !== TacticalRole::Cover) {
                    $spot = $this->choose($member, TacticalRole::Cover, $taken, $flanks, $searched);
                }
                if ($spot === null) {
                    continue;
                }
                $plan[$member->key] = $spot;
                $taken[] = $spot->position;
                if ($spot->role === TacticalRole::Flank) {
                    $flanks[] = $this->side($spot->position);
                } elseif ($spot->role === TacticalRole::Search) {
                    $searched[] = $this->bearing($spot->position);
                }
            }
        }
        ksort($plan, SORT_STRING);

        return $plan;
    }

    /**
     * @param list<Vec3> $taken
     * @param list<int> $flanks sides already flanked
     * @param list<float> $searched bearings already searched
     */
    private function choose(TacticalMember $member, TacticalRole $role, array $taken, array $flanks, array $searched): ?TacticalSpot
    {
        $query = $this->query;
        $threat = $query->threats[0];
        $spacing = $role === TacticalRole::Search ? $query->searchSpacing : $query->spacing;
        $wantedSide = 0;
        if ($role === TacticalRole::Flank) {
            $balance = array_sum($flanks);
            $wantedSide = $balance > 0 ? -1 : ($balance < 0 ? 1 : (((new Rng($query->seed))->derive('side')->bool()) ? 1 : -1));
        }

        /** @var list<array{float, int}> $scored */
        $scored = [];
        foreach ($this->spots as $i => $spot) {
            foreach ($taken as $other) {
                if (hypot($spot->x - $other->x, $spot->z - $other->z) < $spacing) {
                    continue 2;
                }
            }
            $walk = hypot($spot->x - $member->position->x, $spot->z - $member->position->z);
            $distance = hypot($spot->x - $threat->x, $spot->z - $threat->z);
            $off = abs($distance - $query->preferredDistance);
            switch ($role) {
                case TacticalRole::Cover:
                    $score = -$walk - 0.5 * $off + $this->chance[$i];
                    break;
                case TacticalRole::Flank:
                    $angle = $this->flankAngleOf($spot);
                    if ($angle < $query->flankAngle) {
                        continue 2;
                    }
                    $score = -0.3 * $walk - 0.5 * $off - abs($angle - 90.0) / 15.0 + $this->chance[$i] * 2.0
                        + ($this->side($spot) === $wantedSide ? 1000.0 : 0.0);
                    break;
                case TacticalRole::Ambush:
                    // Mostly chance: an ambush that always lies in the same place is none.
                    $score = -0.2 * $walk - 0.3 * $off + $this->chance[$i] * 12.0;
                    break;
                case TacticalRole::Search:
                    if ($distance > $query->searchRadius) {
                        continue 2;
                    }
                    $spread = 180.0;
                    $bearing = $this->bearing($spot);
                    foreach ($searched as $other) {
                        $difference = abs($bearing - $other);
                        $spread = min($spread, $difference > 180.0 ? 360.0 - $difference : $difference);
                    }
                    $score = $spread / 18.0 - 0.2 * $walk + $this->chance[$i] * 2.0;
                    break;
            }
            $scored[] = [$score, $i];
        }
        usort($scored, static fn(array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

        foreach ($scored as [, $i]) {
            $spot = $this->spots[$i];
            $peek = null;
            if ($role === TacticalRole::Cover) {
                if (!$this->hiddenFromThreats($i) || ($query->limits->hidden && !$this->hiddenFromObservers($i))) {
                    continue;
                }
                $peek = $this->peek($i);
                if ($peek === null) {
                    continue;
                }
            } elseif ($role === TacticalRole::Flank) {
                if ($query->limits->hidden && !$this->hiddenFromObservers($i)) {
                    continue;
                }
                $peek = $this->sees($spot) ? $spot : $this->peek($i);
                if ($peek === null) {
                    continue;
                }
            } elseif ($role === TacticalRole::Ambush) {
                if (!$this->hiddenFromObservers($i)) {
                    continue;
                }
                $peek = $this->peek($i);
                if ($peek === null) {
                    continue;
                }
            } elseif ($query->limits->hidden && !$this->hiddenFromObservers($i)) {
                continue;
            }
            if ($this->grid->findPath($member->position, $spot) === null) {
                continue;
            }

            return new TacticalSpot($role, $spot, $peek);
        }

        return null;
    }

    private function hiddenFromThreats(int $i): bool
    {
        return $this->hiddenFromThreats[$i] ??= $this->query->limits->hiddenFrom($this->spots[$i], $this->threatEyes, $this->boxes);
    }

    private function hiddenFromObservers(int $i): bool
    {
        return $this->hiddenFromObservers[$i] ??= $this->query->limits->hiddenFrom($this->spots[$i], $this->eyes, $this->boxes);
    }

    /** The nearest step aside from which the threat, or for an ambush an expected point, can be seen. */
    private function peek(int $i): ?Vec3
    {
        if (array_key_exists($i, $this->peeks)) {
            return $this->peeks[$i];
        }
        $spot = $this->spots[$i];
        $threat = $this->query->threats[0];
        $dx = $threat->x - $spot->x;
        $dz = $threat->z - $spot->z;
        $length = max(1e-6, hypot($dx, $dz));
        for ($step = 1; $step <= self::PEEK_STEPS; $step++) {
            foreach ([1.0, -1.0] as $side) {
                $reach = $side * $step * $this->query->peekStep;
                $peek = new Vec3($spot->x - $dz / $length * $reach, $spot->y, $spot->z + $dx / $length * $reach);
                if ($this->grid->isWalkable($peek) && $this->grid->lineWalkable($spot, $peek)
                    && $this->ground->permits($peek, $this->eyes, $this->boxes) && $this->sees($peek)) {
                    return $this->peeks[$i] = $peek;
                }
            }
        }

        return $this->peeks[$i] = null;
    }

    /** Whether somebody standing here sees a threat or an expected point. */
    private function sees(Vec3 $from): bool
    {
        $query = $this->query;
        $eye = $from->y + $query->threatEyeHeight;
        foreach ([...$query->threats, ...$query->expected] as $target) {
            if (!$this->boxes->blocksSegment($from->x, $eye, $from->z, $target->x, $target->y + $query->threatEyeHeight, $target->z)) {
                return true;
            }
        }

        return false;
    }

    /** Degrees between the way to the squad and the way to the spot, seen from the threat. */
    private function flankAngleOf(Vec3 $spot): float
    {
        [$sx, $sz] = $this->approach();
        $threat = $this->query->threats[0];
        $x = $spot->x - $threat->x;
        $z = $spot->z - $threat->z;

        return rad2deg(abs(atan2($x * $sz - $z * $sx, $x * $sx + $z * $sz)));
    }

    /** -1 or 1: on which side of the approach a spot lies. */
    private function side(Vec3 $spot): int
    {
        [$sx, $sz] = $this->approach();
        $threat = $this->query->threats[0];

        return ($spot->x - $threat->x) * $sz - ($spot->z - $threat->z) * $sx >= 0.0 ? 1 : -1;
    }

    /** @return array{float, float} from the threat toward the middle of the squad */
    private function approach(): array
    {
        $x = $z = 0.0;
        foreach ($this->query->members as $member) {
            $x += $member->position->x;
            $z += $member->position->z;
        }
        $count = count($this->query->members);
        $threat = $this->query->threats[0];

        return [$x / $count - $threat->x, $z / $count - $threat->z];
    }

    private function bearing(Vec3 $spot): float
    {
        $threat = $this->query->threats[0];

        return rad2deg(atan2($spot->x - $threat->x, $spot->z - $threat->z));
    }
}
