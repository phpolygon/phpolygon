<?php

declare(strict_types=1);

namespace PHPolygon\Tactics;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;

/**
 * A copy of what blocks the view, as plain numbers that can go to a worker thread: axis-aligned boxes, tested with
 * the rules of {@see \PHPolygon\Physics\Raycaster3D::segmentBlocked()} (touching counts, a box containing the start
 * does not block, triggers are left out). A turned collider counts as its world bounding box; mesh and heightmap
 * colliders are not copied.
 */
final class SightBoxes
{
    /** @var list<float> min x, y, z, max x, y, z per box */
    private array $boxes = [];

    private int $revision = 0;

    public static function fromWorld(World $world): self
    {
        $copy = new self();
        foreach ($world->query(BoxCollider3D::class, Transform3D::class) as $entity) {
            $box = $entity->get(BoxCollider3D::class);
            if ($box->isTrigger) {
                continue;
            }
            $matrix = $entity->get(Transform3D::class)->getWorldMatrix();
            $xs = $ys = $zs = [];
            foreach ([-0.5, 0.5] as $x) {
                foreach ([-0.5, 0.5] as $y) {
                    foreach ([-0.5, 0.5] as $z) {
                        $corner = $matrix->transformPoint(new Vec3(
                            $box->offset->x + $x * $box->size->x,
                            $box->offset->y + $y * $box->size->y,
                            $box->offset->z + $z * $box->size->z,
                        ));
                        $xs[] = $corner->x;
                        $ys[] = $corner->y;
                        $zs[] = $corner->z;
                    }
                }
            }
            $copy->add(new Vec3(min($xs), min($ys), min($zs)), new Vec3(max($xs), max($ys), max($zs)));
        }

        return $copy;
    }

    public function add(Vec3 $min, Vec3 $max): void
    {
        array_push($this->boxes, $min->x, $min->y, $min->z, $max->x, $max->y, $max->z);
        $this->revision++;
    }

    /** Counts the changes, so a holder of a copy knows when it is stale. */
    public function revision(): int
    {
        return $this->revision;
    }

    /** The boxes as a byte string, for {@see fromString()} in another thread. */
    public function toString(): string
    {
        return $this->boxes === [] ? '' : pack('e*', ...$this->boxes);
    }

    public static function fromString(string $bytes, int $revision = 0): self
    {
        $copy = new self();
        if ($bytes !== '') {
            /** @var array<int, float> $values */
            $values = unpack('e*', $bytes);
            $copy->boxes = array_values($values);
        }
        $copy->revision = $revision;

        return $copy;
    }

    public function blocks(Vec3 $from, Vec3 $to): bool
    {
        return $this->blocksSegment($from->x, $from->y, $from->z, $to->x, $to->y, $to->z);
    }

    /** {@see blocks()} without the vectors, for the planner's inner loop. */
    public function blocksSegment(float $ax, float $ay, float $az, float $bx, float $by, float $bz): bool
    {
        $boxes = $this->boxes;
        $minX = $ax < $bx ? $ax : $bx;
        $maxX = $ax < $bx ? $bx : $ax;
        $minY = $ay < $by ? $ay : $by;
        $maxY = $ay < $by ? $by : $ay;
        $minZ = $az < $bz ? $az : $bz;
        $maxZ = $az < $bz ? $bz : $az;
        $dx = $bx - $ax;
        $dy = $by - $ay;
        $dz = $bz - $az;
        for ($i = 0, $n = count($boxes); $i < $n; $i += 6) {
            $x0 = $boxes[$i];
            $y0 = $boxes[$i + 1];
            $z0 = $boxes[$i + 2];
            $x1 = $boxes[$i + 3];
            $y1 = $boxes[$i + 4];
            $z1 = $boxes[$i + 5];
            if ($maxX < $x0 || $minX > $x1 || $maxZ < $z0 || $minZ > $z1 || $maxY < $y0 || $minY > $y1) {
                continue;
            }
            if ($ax >= $x0 && $ax <= $x1 && $ay >= $y0 && $ay <= $y1 && $az >= $z0 && $az <= $z1) {
                continue;
            }
            $enter = 0.0;
            $leave = 1.0;
            // A nearly parallel axis needs no test: the bounds above already placed the segment inside its slab.
            if ($dx > 1e-9 || $dx < -1e-9) {
                $a = ($x0 - $ax) / $dx;
                $b = ($x1 - $ax) / $dx;
                $enter = max($enter, $a < $b ? $a : $b);
                $leave = min($leave, $a < $b ? $b : $a);
            }
            if ($dy > 1e-9 || $dy < -1e-9) {
                $a = ($y0 - $ay) / $dy;
                $b = ($y1 - $ay) / $dy;
                $enter = max($enter, $a < $b ? $a : $b);
                $leave = min($leave, $a < $b ? $b : $a);
            }
            if ($dz > 1e-9 || $dz < -1e-9) {
                $a = ($z0 - $az) / $dz;
                $b = ($z1 - $az) / $dz;
                $enter = max($enter, $a < $b ? $a : $b);
                $leave = min($leave, $a < $b ? $b : $a);
            }
            if ($enter <= $leave) {
                return true;
            }
        }

        return false;
    }
}
