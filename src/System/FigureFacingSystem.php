<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Character\FigureStance;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Component\FigureFacing;
use PHPolygon\Component\HumanoidHaul;
use PHPolygon\Component\NameTag;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\ComponentInterface;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\SceneLoaded;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;

/**
 * The addressed figure turns to the viewer, head first, and back afterwards to
 * exactly the pose it was built in. It turns about its ground anchor through
 * {@see FigureStance::standingTransforms()}, so no sole sinks while it turns.
 * World matrices are written directly, so the order relative to
 * Transform3DSystem does not matter. Only turning figures cost anything.
 */
class FigureFacingSystem extends AbstractSystem
{
    /** Exponential approach rate (1/s). */
    private const float EASE = 6.0;

    /** The head turns this much faster than the body ... */
    private const float HEAD_SPEEDUP = 2.0;

    /** ... but never more than this far ahead of it (rad). */
    private const float HEAD_LEAD = 1.0;

    /** Below this (rad) a facing has arrived and snaps. */
    private const float ARRIVED = 0.002;

    /** @var array<int, true> figures currently turning */
    private array $awake = [];

    /** How many figures there were when the parts were last looked up; -1 = look up again. */
    private int $indexedFacings = -1;

    /** @var ?list<string> */
    private ?array $partNames = null;

    /**
     * @param \Closure(): ?int $activeFigure root entity id of the addressed figure (null = nobody)
     * @param class-string<ComponentInterface> $viewer component marking the entity figures turn to
     */
    public function __construct(
        private readonly FigureStance $stance,
        private readonly \Closure $activeFigure,
        private readonly string $viewer,
        ?EventDispatcher $events = null,
    ) {
        $events?->listen(SceneLoaded::class, function (): void {
            $this->awake = [];
            $this->indexedFacings = -1;
        });
    }

    /** Whether no figure is turning right now. */
    public function isIdle(): bool
    {
        return $this->awake === [];
    }

    /** How far the addressed figure still looks after the viewer. */
    protected function lookRange(World $world, int $id, FigureFacing $facing): float
    {
        return $facing->lookRange;
    }

    /** A figure starts turning (e.g. make instanced parts live). */
    protected function onWake(World $world, int $id, FigureFacing $facing): void {}

    /** A figure is back in its built pose. */
    protected function onSleep(World $world, int $id, FigureFacing $facing): void {}

    /**
     * A figure was re-posed (e.g. update an interaction outline).
     *
     * @param list<array{0: string, 1: Mat4}> $parts mesh id and world matrix of every posed part
     */
    protected function onPosed(World $world, int $id, FigureFacing $facing, array $parts): void {}

    public function update(World $world, float $dt): void
    {
        // Look the parts up once per build / load, not when first addressed.
        $facings = $world->componentCount(FigureFacing::class);
        if ($facings !== $this->indexedFacings) {
            $this->indexedFacings = $facings;
            $this->indexParts($world);
        }

        $active = ($this->activeFigure)();
        if ($active !== null && !isset($this->awake[$active])
            && $world->isAlive($active) && $world->hasComponent($active, FigureFacing::class)) {
            $this->awake[$active] = true;
            $this->onWake($world, $active, $world->getComponent($active, FigureFacing::class));
        }
        if ($this->awake === []) {
            return;
        }

        $viewer = null;
        foreach ($this->awake as $id => $_) {
            if (!$world->isAlive($id)) {
                unset($this->awake[$id]);
                continue;
            }
            $facing = $world->getComponent($id, FigureFacing::class);

            $target = $facing->baseYaw;
            if ($id === $active) {
                $viewer ??= $this->viewerPosition($world);
                $range = $this->lookRange($world, $id, $facing);
                if ($viewer !== null) {
                    $dx = $viewer->x - $facing->anchor->x;
                    $dz = $viewer->z - $facing->anchor->z;
                    $d = hypot($dx, $dz);
                    if ($d > 0.05 && $d <= $range) {
                        $target = atan2(-$dx, -$dz);
                    }
                }
            }

            $facing->yaw = self::approach($facing->yaw, $target, $facing->turnSpeed, $dt, 1.0);
            $head = self::approach($facing->headYaw, $target, $facing->turnSpeed * self::HEAD_SPEEDUP, $dt, self::HEAD_SPEEDUP);
            $lead = self::wrap($head - $facing->yaw);
            $facing->headYaw = $facing->yaw + max(-self::HEAD_LEAD, min(self::HEAD_LEAD, $lead));

            $rest = $id !== $active
                && abs(self::wrap($facing->yaw - $facing->baseYaw)) < self::ARRIVED
                && abs(self::wrap($facing->headYaw - $facing->baseYaw)) < self::ARRIVED;
            if ($rest) {
                // Back home: the exact built pose, then let go.
                $facing->yaw = $facing->baseYaw;
                $facing->headYaw = $facing->baseYaw;
                $this->pose($world, $id, $facing, $facing->baseSoles);
                $this->onSleep($world, $id, $facing);
                unset($this->awake[$id]);
                continue;
            }
            $this->pose($world, $id, $facing, FigureStance::solesAt($facing->soleTable, $facing->yaw));
        }
    }

    /** Ease toward $target the short way round: exponential, capped at $speed rad/s. */
    private static function approach(float $current, float $target, float $speed, float $dt, float $easeScale): float
    {
        $diff = self::wrap($target - $current);
        if (abs($diff) < self::ARRIVED) {
            return $target;
        }
        $step = $diff * (1.0 - exp(-self::EASE * $easeScale * $dt));
        $max = $speed * $dt;

        return $current + max(-$max, min($max, $step));
    }

    /** Angle into (-pi, pi]. */
    private static function wrap(float $a): float
    {
        return atan2(sin($a), cos($a));
    }

    private function viewerPosition(World $world): ?Vec3
    {
        foreach ($world->query($this->viewer, Transform3D::class) as $entity) {
            return $entity->get(Transform3D::class)->getWorldPosition();
        }

        return null;
    }

    /**
     * One pass over the names, then the exact "<prefix>_<Part>" per known part: a
     * prefix match would also hit "guard_2_Torso" for "guard".
     */
    private function indexParts(World $world): void
    {
        $pending = [];
        foreach ($world->query(FigureFacing::class) as $entity) {
            $facing = $entity->get(FigureFacing::class);
            if ($facing->partIds === [] && $facing->entityPrefix !== '') {
                $pending[] = $facing;
            }
        }
        if ($pending === []) {
            return;
        }

        $byName = [];
        foreach ($world->query(NameTag::class, Transform3D::class) as $entity) {
            $byName[$entity->get(NameTag::class)->name] = $entity->id;
        }
        $this->partNames ??= array_keys($this->stance->standingTransforms(new Vec3(0.0, 0.0, 0.0), 0.0));
        foreach ($pending as $facing) {
            foreach ($this->partNames as $part) {
                $partId = $byName[HumanoidLayout::partName($facing->entityPrefix, $part)] ?? null;
                if ($partId !== null) {
                    $facing->partIds[$part] = $partId;
                }
            }
        }
    }

    /** @param array<int, float> $soles */
    private function pose(World $world, int $id, FigureFacing $facing, array $soles): void
    {
        $posed = [];
        $haul = $world->tryGetComponent($id, HumanoidHaul::class);
        $haul = $haul instanceof HumanoidHaul ? $haul : null;
        foreach ($this->stance->standingTransforms($facing->anchor, $facing->yaw, $soles, $facing->headYaw, $haul) as $name => [$pos, $rot, $scale, $mesh]) {
            $partId = $facing->partIds[$name] ?? null;
            if ($partId === null || !$world->isAlive($partId)) {
                continue;
            }
            $t = $world->getComponent($partId, Transform3D::class);
            $t->position = $pos;
            $t->rotation = $rot;
            $t->worldMatrix = $t->getLocalMatrix();
            $posed[] = [$mesh, $t->worldMatrix];
        }
        $this->onPosed($world, $id, $facing, $posed);
    }
}
