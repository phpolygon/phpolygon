<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Conversation;
use PHPolygon\Component\IdleLook;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Angle;
use PHPolygon\Math\KeyedRandom;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Social\ConversationBeat;

/**
 * Standing figures that are alive: {@see IdleLook} wanders body and head, {@see Conversation} turns two figures to each
 * other and runs a seeded small-talk course (speaker gestures, listener nods). Both are deterministic - a function of
 * the seed and the time they have run, never of the frame rate or a global random generator.
 *
 * The body yaw is written to the figure's {@see Transform3D}; the head heading and the gesture are outputs on the
 * components for the game's rig, and a {@see PosePlayer} on the figure gets the clips the conversation names. Register it
 * after whatever moves the figure (navigation, {@see HaulLinkSystem}) and before Transform3DSystem and PosePlayerSystem.
 * A figure with a conversation ignores its IdleLook; `Conversation::stop()` hands it back.
 */
class IdleSocialSystem extends AbstractSystem
{
    private int $tick = 0;

    public function update(World $world, float $dt): void
    {
        $this->tick++;
        $ids = array_keys($world->componentPool(Conversation::class));
        sort($ids);
        foreach ($ids as $id) {
            $half = $world->tryGetComponent($id, Conversation::class);
            if ($half instanceof Conversation) {
                $this->converse($world, $id, $half, $dt);
            }
        }

        $ids = array_keys($world->componentPool(IdleLook::class));
        sort($ids);
        foreach ($ids as $id) {
            $look = $world->tryGetComponent($id, IdleLook::class);
            $transform = $world->tryGetComponent($id, Transform3D::class);
            if ($look instanceof IdleLook && $look->enabled && $transform instanceof Transform3D && !$world->hasComponent($id, Conversation::class)) {
                $this->look($look, $transform, $dt);
            }
        }
    }

    private function converse(World $world, int $id, Conversation $half, float $dt): void
    {
        if ($half->clock->tick !== $this->tick) {
            $half->clock->tick = $this->tick;
            $this->gather($world, $half, $dt);
            if ($half->clock->ready) {
                $half->clock->seconds += max(0.0, $dt);
            }
        }
        $ready = $half->clock->ready;
        $beat = $half->timeline->at($half->clock->seconds);
        $half->speaking = $ready && $beat->isSpeaking($half->participant);
        $half->gesture = $ready ? $beat->gestureOf($half->participant) : '';

        $transform = $world->tryGetComponent($id, Transform3D::class);
        if ($transform instanceof Transform3D) {
            $half->yaw ??= self::yawOf($transform);
            // Listeners (and everyone still walking up) look at the speaker; the speaker at the middle of the others.
            $target = $half->speaking || !$ready
                ? $this->centreOfOthers($world, $half)
                : $this->positionOf($world, $half->members[$beat->speaker] ?? 0);
            if ($target !== null) {
                $dx = $target->x - $transform->position->x;
                $dz = $target->z - $transform->position->z;
                if (hypot($dx, $dz) > 0.05) {
                    $bearing = Angle::heading($dx, $dz);
                    $half->yaw = Angle::turn($half->yaw, $bearing, $half->turnSpeed * $dt);
                    $lead = max(-$half->headLimit, min($half->headLimit, Angle::wrap($bearing - $half->yaw)));
                    $half->headYaw = Angle::turn($half->headYaw, $lead, 2.0 * $half->turnSpeed * $dt);
                }
            }
            if ($half->driveBody && !$half->walking) {
                $transform->rotation = Quaternion::fromEuler(0.0, $half->yaw, 0.0);
            }
        }

        $player = $world->tryGetComponent($id, PosePlayer::class);
        if ($player instanceof PosePlayer) {
            $this->play($player, $half, $beat);
        }
    }

    /**
     * Once per tick for the whole conversation: figures with a gather distance walk up to the others; the course runs
     * when nobody is still walking.
     */
    private function gather(World $world, Conversation $any, float $dt): void
    {
        $any->clock->ready = true;
        foreach ($any->members as $member) {
            $half = $world->isAlive($member) ? $world->tryGetComponent($member, Conversation::class) : null;
            $transform = $half instanceof Conversation ? $world->tryGetComponent($member, Transform3D::class) : null;
            if (!$half instanceof Conversation || !$transform instanceof Transform3D || $half->gatherDistance <= 0.0) {
                continue;
            }
            $near = null;
            foreach ($any->members as $other) {
                $at = $other === $member ? null : $this->positionOf($world, $other);
                if ($at !== null) {
                    $d = hypot($at->x - $transform->position->x, $at->z - $transform->position->z);
                    $near = $near === null ? $d : min($near, $d);
                }
            }
            $centre = $this->centreOfOthers($world, $half);
            $limit = $half->gatherDistance + ($half->walking ? 0.0 : ($half->clock->seconds > 0.0 ? 0.5 : 0.05));
            $half->walking = $near !== null && $centre !== null && $near > $limit;
            $agent = $world->tryGetComponent($member, NavMeshAgent::class);
            if ($half->walking && $centre !== null && $near !== null) {
                $dx = $centre->x - $transform->position->x;
                $dz = $centre->z - $transform->position->z;
                $length = hypot($dx, $dz);
                $step = min($half->walkSpeed * $dt, max(0.0, $near - $half->gatherDistance));
                if ($length > 1e-6 && $dt > 0.0) {
                    $transform->position = new Vec3(
                        $transform->position->x + $dx / $length * $step,
                        $transform->position->y,
                        $transform->position->z + $dz / $length * $step,
                    );
                    $half->yaw = Angle::heading($dx, $dz);
                    $transform->rotation = Quaternion::fromEuler(0.0, $half->yaw, 0.0);
                    if ($agent instanceof NavMeshAgent) {
                        $agent->currentVelocity = new Vec3($dx / $length * $step / $dt, 0.0, $dz / $length * $step / $dt);
                    }
                }
                $any->clock->ready = false;
            } elseif ($agent instanceof NavMeshAgent && $half->gatherDistance > 0.0) {
                $agent->currentVelocity = Vec3::zero();
            }
        }
    }

    private function positionOf(World $world, int $id): ?Vec3
    {
        $transform = $world->isAlive($id) ? $world->tryGetComponent($id, Transform3D::class) : null;

        return $transform instanceof Transform3D ? $transform->position : null;
    }

    /** Middle of the other participants' positions; null when there is nobody. */
    private function centreOfOthers(World $world, Conversation $half): ?Vec3
    {
        $x = 0.0;
        $z = 0.0;
        $n = 0;
        foreach ($half->members as $index => $member) {
            if ($index === $half->participant) {
                continue;
            }
            $at = $this->positionOf($world, $member);
            if ($at !== null) {
                $x += $at->x;
                $z += $at->z;
                $n++;
            }
        }

        return $n === 0 ? null : new Vec3($x / $n, 0.0, $z / $n);
    }
    private function play(PosePlayer $player, Conversation $half, ConversationBeat $beat): void
    {
        $clip = match ($half->gesture) {
            ConversationBeat::GESTURE => self::pick($half->gestureClips, $beat->variant),
            ConversationBeat::NOD => self::pick($half->nodClips, $beat->variant),
            default => $half->speaking ? $half->speakClip : $half->listenClip,
        };
        if ($clip === '') {
            return;
        }
        // A one-shot is started once per slot; the idle clips just keep playing.
        $slot = $half->gesture === '' ? -1 : $beat->turn * 1_000_003 + $beat->variant;
        if ($clip === $half->playing && $slot === $half->lastVariant) {
            return;
        }
        $player->play($clip, $half->blend, restart: $slot !== $half->lastVariant);
        $half->playing = $clip;
        $half->lastVariant = $slot;
    }

    /** @param list<string> $clips */
    private static function pick(array $clips, int $variant): string
    {
        return $clips === [] ? '' : $clips[$variant % count($clips)];
    }

    private function look(IdleLook $look, Transform3D $transform, float $dt): void
    {
        if ($look->baseYaw === null) {
            $look->baseYaw = self::yawOf($transform);
            $look->yaw = $look->baseYaw;
        }
        $look->time += max(0.0, $dt);

        $leg = (int) floor($look->time / max($look->period, 1e-3));
        $target = $look->baseYaw + KeyedRandom::between("look:{$look->seed}:body:{$leg}", -$look->range, $look->range);
        $look->yaw = Angle::turn($look->yaw, $target, $look->turnSpeed * $dt);

        $headLeg = (int) floor($look->time / max($look->headPeriod, 1e-3));
        $headTarget = KeyedRandom::between("look:{$look->seed}:head:{$headLeg}", -$look->headRange, $look->headRange);
        $look->headYaw = Angle::turn($look->headYaw, $headTarget, 2.0 * $look->turnSpeed * $dt);

        if ($look->driveBody) {
            $transform->rotation = Quaternion::fromEuler(0.0, $look->yaw, 0.0);
        }
    }

    private static function yawOf(Transform3D $transform): float
    {
        $forward = $transform->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));

        return Angle::heading($forward->x, $forward->z);
    }
}
