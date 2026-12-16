<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Conversation;
use PHPolygon\Component\HaulerBrain;
use PHPolygon\Component\HaulLink;
use PHPolygon\Component\IdleLook;
use PHPolygon\Component\RouteFollower;
use PHPolygon\Component\Signals;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Transport\HaulerJob;

/**
 * Runs the work cycle of every {@see HaulerBrain}: puts the job of the round on the {@see RouteFollower}, keeps the next one queued
 * so a lap of one job runs into a lap of another on the home point without a jump, counts the rounds, lets the hauler rest at the
 * rest stops of its job (the figure of a cart steps aside, faces a machine or looks around), pairs the breaks of two haulers (the
 * first to arrive waits a bounded time for the other, then the two walk up to each other and talk) and runs the idle look-around
 * while a hauler rests alone.
 *
 * What the game gives in: `$jobs` (`fn (string $key): array<string, HaulerJob>`, asked once per key and cached), `$pick`
 * (`fn (HaulerBrain $brain, int $round, array $jobs): string`, the job name of a round: from the game's own state, e.g. whether a
 * device was repaired), `$paused` (menu or pause: the clock stands). It reads no input, writes no cargo and no world state: the game
 * reads {@see HaulerBrain::$job}, `$resting`, `$round` and the follower's sample to draw what a stop means.
 *
 * Register AFTER {@see RouteFollowerSystem} and before {@see HaulLinkSystem}, the navigation and the walk animation; one per world.
 * Haulers whose entity is dormant are skipped. Nothing is saved but the round counter: everything else follows from the job and the
 * route clock, which starts at {@see HaulerBrain::$startClock} after a load.
 */
final class HaulerBrainSystem extends AbstractSystem
{
    /** Seconds a rest pose takes to settle in or out. */
    public float $restEase = 0.5;

    /** Longest a hauler waits at its break stop for a partner that is on its way (s). */
    public float $chatWait = 8.0;

    /** Shortest a chat lasts once the two stand together (s): the route clock waits. */
    public float $chatSeconds = 6.0;

    /** Distance the two stand apart for a chat (m) and the pace of the walk-up (m/s). */
    public float $chatDistance = 1.3;
    public float $chatWalkSpeed = 1.0;

    /** How far a resting cart figure steps aside, along the cart's own X (m). */
    public float $restStep = 0.9;

    /** @var array<string, array<string, HaulerJob>> */
    private array $cache = [];

    /**
     * @param \Closure(string): array<string, HaulerJob> $jobs
     * @param \Closure(HaulerBrain, int, array<string, HaulerJob>): string $pick
     * @param (\Closure(): bool)|null $paused
     */
    public function __construct(
        private readonly \Closure $jobs,
        private readonly \Closure $pick,
        private readonly ?\Closure $paused = null,
    ) {}

    public function update(World $world, float $dt): void
    {
        if ($world->componentCount(HaulerBrain::class) === 0) {
            return;
        }
        $paused = $this->paused !== null && ($this->paused)();
        /** @var array<string, array{brain: HaulerBrain, id: int, job: ?HaulerJob, signals: Signals}> $infos */
        $infos = [];
        $ids = array_keys($world->componentPool(HaulerBrain::class));
        sort($ids);
        foreach ($ids as $id) {
            $brain = $world->tryGetComponent($id, HaulerBrain::class);
            $follower = $world->tryGetComponent($id, RouteFollower::class);
            $signals = $world->tryGetComponent($id, Signals::class);
            if (!$brain instanceof HaulerBrain || !$follower instanceof RouteFollower || !$signals instanceof Signals || $world->isDormant($id)) {
                continue;
            }
            $jobs = $this->cache[$brain->key] ??= ($this->jobs)($brain->key);
            if ($jobs === []) {
                continue;
            }
            $this->followers[$brain->key] = $follower;
            $infos[$brain->key] = ['brain' => $brain, 'id' => $id, 'job' => $this->step($brain, $follower, $signals, $jobs, $paused, $dt), 'signals' => $signals];
        }
        $this->social($world, $infos, $dt);
    }

    /** @param array<string, HaulerJob> $jobs */
    private function step(HaulerBrain $brain, RouteFollower $follower, Signals $signals, array $jobs, bool $paused, float $dt): ?HaulerJob
    {
        if ($follower->runChannel === '') {
            $follower->runChannel = $brain->runChannel;
        }
        $signals->set($follower->runChannel, $brain->enabled && !$paused);
        if (!$brain->enabled) {
            $brain->resting = false;
            $brain->rest = $this->ease($brain->rest, 0.0, $dt / max(1e-3, $this->restEase));

            return null;
        }
        if ($brain->job === '' || !isset($jobs[$brain->job])) {
            $this->start($brain, $follower, $jobs[$this->pickJob($brain, $brain->round, $jobs)]);
        }
        $this->followRounds($brain, $follower, $jobs);

        $job = $jobs[$brain->job];
        $sample = $follower->sample;
        $brain->resting = $sample !== null && $job->isRest($sample->stopIndex);
        $brain->rest = $this->ease($brain->rest, $brain->resting ? 1.0 : 0.0, $dt / max(1e-3, $this->restEase));
        $brain->restTime = $brain->resting ? $brain->restTime + $dt : 0.0;

        return $job;
    }

    /** @param array<string, HaulerJob> $jobs */
    private function pickJob(HaulerBrain $brain, int $round, array $jobs): string
    {
        $name = ($this->pick)($brain, $round, $jobs);
        if (!isset($jobs[$name])) {
            throw new \RuntimeException("HaulerBrainSystem: the pick closure named '{$name}', which is not a job of '{$brain->key}'");
        }

        return $name;
    }

    private function start(HaulerBrain $brain, RouteFollower $follower, HaulerJob $job): void
    {
        $follower->cancelQueuedRoute();
        $follower->setPoints($this->shifted($job, $brain));
        $follower->stops = [];
        foreach ($job->stops as [$distance, $seconds]) {
            $follower->addStop($distance, $seconds);
        }
        $follower->clock = $brain->startClock;
        $brain->job = $job->name;
        $brain->queued = '';
        $brain->lapsSeen = $follower->laps;
    }

    /**
     * Counts finished laps and keeps the job of the next lap queued on the follower, which takes it over at the wrap.
     *
     * @param array<string, HaulerJob> $jobs
     */
    private function followRounds(HaulerBrain $brain, RouteFollower $follower, array $jobs): void
    {
        $brain->lapsSeen ??= $follower->laps;
        if ($follower->laps > $brain->lapsSeen) {
            $brain->round += $follower->laps - $brain->lapsSeen;
            $brain->lapsSeen = $follower->laps;
            if ($brain->queued !== '') {
                $brain->job = $brain->queued;
                $brain->queued = '';
            }
        }
        $wanted = $this->pickJob($brain, $brain->round + 1, $jobs);
        if ($wanted === $brain->job) {
            if ($brain->queued !== '') {
                $follower->cancelQueuedRoute();
                $brain->queued = '';
            }
        } elseif ($wanted !== $brain->queued) {
            $next = $jobs[$wanted];
            $follower->queueRoute($this->shifted($next, $brain), $next->stops);
            $brain->queued = $wanted;
        }
    }

    /** @return list<Vec3> */
    private function shifted(HaulerJob $job, HaulerBrain $brain): array
    {
        return array_map(static fn (Vec3 $p): Vec3 => $p->add($brain->offset), $job->points);
    }

    /**
     * Rest behaviour: pairing of breaks, conversations, the rest pose of a cart figure, the look-around.
     *
     * @param array<string, array{brain: HaulerBrain, id: int, job: ?HaulerJob, signals: Signals}> $infos
     */
    private function social(World $world, array $infos, float $dt): void
    {
        foreach ($infos as $key => $info) {
            $brain = $info['brain'];
            $job = $info['job'];
            $self = $brain->figureId ?? $info['id'];
            $partnerInfo = $brain->partner !== '' ? ($infos[$brain->partner] ?? null) : null;
            $isBreak = $brain->resting && $job !== null && $job->social;
            $pJob = $partnerInfo['job'] ?? null;
            $together = $isBreak && $partnerInfo !== null && $partnerInfo['brain']->resting && $pJob !== null && $pJob->social;

            // The first to arrive waits (bounded) for a partner that is on its way, so the two breaks coincide.
            if ($isBreak && $partnerInfo !== null && !$together && $this->restProgress($world, $info) < 0.2
                && $brain->held < $this->chatWait && $this->partnerComing($partnerInfo)) {
                $info['signals']->set($brain->runChannel, false);
                $brain->held += $dt;
            } elseif (!$isBreak) {
                $brain->held = 0.0;
            }

            $half = $world->tryGetComponent($self, Conversation::class);
            $talking = $half instanceof Conversation;
            $partnerHalf = $half instanceof Conversation ? $world->tryGetComponent($half->partnerId, Conversation::class) : null;
            $walking = ($half instanceof Conversation && $half->walking) || ($partnerHalf instanceof Conversation && $partnerHalf->walking);
            $brain->chatTime = $talking && !$walking ? $brain->chatTime + $dt : 0.0;
            $brain->chatting = $talking;
            // A chat lasts at least $chatSeconds: the route clock waits while the pair talks and walks up.
            if ($talking && ($walking || $brain->chatTime < $this->chatSeconds)) {
                $info['signals']->set($brain->runChannel, false);
            }
            if ($talking && (!$brain->resting || !$together)) {
                Conversation::stop($world, $self);
            }

            if ($brain->figureId !== null) {
                $this->restFigure($world, $info, $partnerInfo, $together);
            }

            if ($together && strcmp($key, $brain->partner) < 0 && !$world->hasComponent($self, Conversation::class)) {
                $other = $partnerInfo['brain']->figureId ?? $partnerInfo['id'];
                $link = $world->tryGetComponent($self, HaulLink::class);
                if (!$link instanceof HaulLink || $link->restAmount >= 0.99) {
                    $halves = Conversation::start($world, $self, $other, crc32($key . ':' . $brain->partner . ':' . $brain->round));
                    if ($link instanceof HaulLink) {
                        $halves[0]->gatherDistance = $this->chatDistance;
                        $halves[0]->walkSpeed = $this->chatWalkSpeed;
                    }
                }
            }
            $this->lookAround($world, $self, $brain, $isBreak || ($brain->resting && !$talking && !($job?->lookAt instanceof Vec3)), $brain->figureId !== null ? 1.5 : 0.5, $talking);
        }
    }

    /** @param array{brain: HaulerBrain, id: int, job: ?HaulerJob, signals: Signals} $info */
    private function restProgress(World $world, array $info): float
    {
        $follower = $world->tryGetComponent($info['id'], RouteFollower::class);

        return $follower instanceof RouteFollower && $follower->sample !== null ? $follower->sample->dwellProgress : 0.0;
    }

    /**
     * Whether the partner will reach its break soon: on the way to its rest stop, or about to start the lap that has one.
     *
     * @param array{brain: HaulerBrain, id: int, job: ?HaulerJob, signals: Signals} $partnerInfo
     */
    private function partnerComing(array $partnerInfo): bool
    {
        $brain = $partnerInfo['brain'];
        $job = $partnerInfo['job'];
        if ($brain->queued !== '' && ($this->cache[$brain->key][$brain->queued] ?? null)?->social === true) {
            return true;
        }
        if ($job === null || !$job->social) {
            return false;
        }
        $rest = $job->restDistance();
        $follower = $this->followerOf($brain);

        return $rest !== null && $follower !== null && $follower->sample !== null && $follower->sample->distance < $rest - 0.05;
    }

    /** @var array<string, RouteFollower> */
    private array $followers = [];

    private function followerOf(HaulerBrain $brain): ?RouteFollower
    {
        return $this->followers[$brain->key] ?? null;
    }

    /**
     * The resting spot, heading and hands of a cart figure; resumes the carry when the rest is over.
     *
     * @param array{brain: HaulerBrain, id: int, job: ?HaulerJob, signals: Signals} $info
     * @param array{brain: HaulerBrain, id: int, job: ?HaulerJob, signals: Signals}|null $partnerInfo
     */
    private function restFigure(World $world, array $info, ?array $partnerInfo, bool $together): void
    {
        $brain = $info['brain'];
        $figureId = (int) $brain->figureId;
        $link = $world->tryGetComponent($figureId, HaulLink::class);
        if (!$link instanceof HaulLink) {
            return;
        }
        $job = $info['job'];
        if (!$brain->resting || $job === null) {
            if ($link->isResting()) {
                // The way back from a chat spot is a walk, not a jump.
                $from = $link->restStand ?? $link->stand;
                $back = hypot($from->x - $link->stand->x, $from->z - $link->stand->z);
                $link->easeRate = min(2.5, 1.0 / max(0.5, $back));
                $link->resume();
            }

            return;
        }
        $cart = $world->getComponent($info['id'], Transform3D::class);
        $forward = $cart->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
        $aside = new Vec3($link->stand->x + $this->restStep * $job->restSide, $link->stand->y, $link->stand->z);
        if ($job->lookAt instanceof Vec3 && !$job->social) {
            $link->restLookingAt($job->lookAt->add($brain->offset), $aside);
        } elseif ($together && $partnerInfo !== null) {
            $stand = $aside;
            if ($world->hasComponent($figureId, Conversation::class)) {
                // Talking: the conversation moves the figure; the rest spot follows where it stands, in the cart frame.
                $at = $world->getComponent($figureId, Transform3D::class)->position;
                $dx = $at->x - $cart->position->x;
                $dz = $at->z - $cart->position->z;
                $stand = new Vec3($dx * $forward->z - $dz * $forward->x, $link->stand->y, $dx * $forward->x + $dz * $forward->z);
            }
            $link->easeRate = 2.5;
            $link->restLookingAtEntity($partnerInfo['id'], $stand);
        } else {
            $link->easeRate = 2.5;
            $link->rest(atan2($forward->x, $forward->z), $aside);
        }
    }

    /** Turns the idle look-around on while the hauler rests and is not talking. */
    private function lookAround(World $world, int $id, HaulerBrain $brain, bool $on, float $settle, bool $talking): void
    {
        $look = $world->tryGetComponent($id, IdleLook::class);
        if (!$look instanceof IdleLook) {
            return;
        }
        $link = $world->tryGetComponent($id, HaulLink::class);
        $settled = $brain->restTime >= $settle && (!$link instanceof HaulLink || $link->restAmount >= 0.99);
        $want = $on && !$talking && $settled;
        if ($want && !$look->enabled) {
            $look->baseYaw = null;
        }
        $look->enabled = $want;
        if (!$want) {
            $look->headYaw = 0.0;
        }
    }

    private function ease(float $value, float $target, float $step): float
    {
        return $value < $target ? min($target, $value + $step) : max($target, $value - $step);
    }
}
