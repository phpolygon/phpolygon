<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Conversation;
use PHPolygon\Component\IdleLook;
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
            $half->clock->seconds += max(0.0, $dt);
        }
        $beat = $half->timeline->at($half->clock->seconds);
        $half->speaking = $beat->isSpeaking($half->participant);
        $half->gesture = $beat->gestureOf($half->participant);

        $transform = $world->tryGetComponent($id, Transform3D::class);
        $partner = $world->isAlive($half->partnerId) ? $world->tryGetComponent($half->partnerId, Transform3D::class) : null;
        if ($transform instanceof Transform3D) {
            $half->yaw ??= self::yawOf($transform);
            if ($partner instanceof Transform3D) {
                $dx = $partner->position->x - $transform->position->x;
                $dz = $partner->position->z - $transform->position->z;
                if (hypot($dx, $dz) > 0.05) {
                    $bearing = Angle::heading($dx, $dz);
                    $half->yaw = Angle::turn($half->yaw, $bearing, $half->turnSpeed * $dt);
                    $lead = max(-$half->headLimit, min($half->headLimit, Angle::wrap($bearing - $half->yaw)));
                    $half->headYaw = Angle::turn($half->headYaw, $lead, 2.0 * $half->turnSpeed * $dt);
                }
            }
            if ($half->driveBody) {
                $transform->rotation = Quaternion::fromEuler(0.0, $half->yaw, 0.0);
            }
        }

        $player = $world->tryGetComponent($id, PosePlayer::class);
        if ($player instanceof PosePlayer) {
            $this->play($player, $half, $beat);
        }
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
