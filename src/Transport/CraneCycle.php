<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

use PHPolygon\Math\Vec3;

/**
 * One load cycle of an overhead crane as timed segments: raise, travel to the pick place, lower, grip, raise, travel to the
 * drop place, lower, release, raise. Positions are the hook's in the crane's space: x = trolley along the beam, y = hook
 * height, z = bridge. Travel along x and z runs at the same time; every segment eases in and out. Pure: {@see pose()} is a
 * function of the time.
 */
final readonly class CraneCycle
{
    public const string RAISING = 'raising';
    public const string TRAVELLING = 'travelling';
    public const string LOWERING = 'lowering';
    public const string GRIPPING = 'gripping';
    public const string RELEASING = 'releasing';

    /** @var list<array{start: float, duration: float, from: Vec3, to: Vec3, phase: string, carrying: bool}> */
    public array $segments;

    public float $duration;

    /** Second the load is attached and the second it is let go. */
    public float $liftedAt;

    public float $deliveredAt;

    private Vec3 $start;

    public function __construct(
        Vec3 $start,
        Vec3 $pick,
        Vec3 $drop,
        float $safeHeight,
        float $trolleySpeed = 2.0,
        float $bridgeSpeed = 1.5,
        float $hoistSpeed = 1.5,
        float $gripSeconds = 1.0,
    ) {
        $this->start = $start;
        $safe = max($safeHeight, $pick->y, $drop->y);
        $segments = [];
        $clock = 0.0;
        $at = $start;
        $lifted = 0.0;
        $delivered = 0.0;
        $add = static function (Vec3 $to, string $phase, bool $carrying, ?float $seconds = null) use (&$segments, &$clock, &$at, $trolleySpeed, $bridgeSpeed, $hoistSpeed): void {
            $seconds ??= max(
                abs($to->x - $at->x) / max(1e-6, $trolleySpeed),
                abs($to->z - $at->z) / max(1e-6, $bridgeSpeed),
                abs($to->y - $at->y) / max(1e-6, $hoistSpeed),
            );
            if ($seconds > 0.0) {
                $segments[] = ['start' => $clock, 'duration' => $seconds, 'from' => $at, 'to' => $to, 'phase' => $phase, 'carrying' => $carrying];
                $clock += $seconds;
            }
            $at = $to;
        };

        $add(new Vec3($at->x, $safe, $at->z), self::RAISING, false);
        $add(new Vec3($pick->x, $safe, $pick->z), self::TRAVELLING, false);
        $add($pick, self::LOWERING, false);
        $add($pick, self::GRIPPING, false, $gripSeconds);
        $lifted = $clock;
        $add(new Vec3($pick->x, $safe, $pick->z), self::RAISING, true);
        $add(new Vec3($drop->x, $safe, $drop->z), self::TRAVELLING, true);
        $add($drop, self::LOWERING, true);
        $add($drop, self::RELEASING, true, $gripSeconds);
        $delivered = $clock;
        $add(new Vec3($drop->x, $safe, $drop->z), self::RAISING, false);

        $this->segments = $segments;
        $this->duration = $clock;
        $this->liftedAt = $lifted;
        $this->deliveredAt = $delivered;
    }

    /** @return array{position: Vec3, phase: string, carrying: bool} */
    public function pose(float $time): array
    {
        $pose = null;
        foreach ($this->segments as $s) {
            if ($pose !== null && $time < $s['start']) {
                break;
            }
            $u = max(0.0, min(1.0, ($time - $s['start']) / $s['duration']));
            $e = $u * $u * (3.0 - 2.0 * $u);
            $from = $s['from'];
            $to = $s['to'];
            $pose = [
                'position' => new Vec3(
                    $from->x + ($to->x - $from->x) * $e,
                    $from->y + ($to->y - $from->y) * $e,
                    $from->z + ($to->z - $from->z) * $e,
                ),
                'phase' => $s['phase'],
                'carrying' => $time >= $this->liftedAt && $time < $this->deliveredAt,
            ];
        }

        return $pose ?? ['position' => $this->start, 'phase' => self::RAISING, 'carrying' => false];
    }
}
