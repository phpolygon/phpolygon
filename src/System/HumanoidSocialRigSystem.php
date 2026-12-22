<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Character\SocialRig;
use PHPolygon\Component\Conversation;
use PHPolygon\Component\IdleLook;
use PHPolygon\Component\NameTag;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\SkinnedPartPoses;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Social\ConversationBeat;

/**
 * Head turn, nod and a hand gesture for humanoid figures without a {@see PosePlayer}, driven by what {@see IdleSocialSystem}
 * puts on {@see Conversation} and {@see IdleLook}: the head follows `$headYaw`, a `nod` beat nods it, a `gesture` beat raises
 * and moves the right hand ({@see SocialRig}). Everything is eased (about a fifth of a second), so a beat starts and ends
 * smoothly, and a figure that leaves its conversation is put back to its stand pose.
 *
 * Writes the head parts and the right arm only, as flat parts named "<figure>_<Part>" under the figure root, so it does not
 * fight {@see HumanoidWalkSystem} for a standing figure; a figure that walks away mid-gesture gets its arm from the walk
 * system again. Register after {@see IdleSocialSystem} and {@see HumanoidWalkSystem}, before Transform3DSystem.
 */
class HumanoidSocialRigSystem extends AbstractSystem
{
    /** How fast a gesture or nod comes and goes: share of the full change per second. */
    private const float EASE = 5.0;

    /** Peak head nod, radians, and its rate. */
    private const float NOD_ANGLE = 0.3;
    private const float NOD_HZ = 2.2;

    private readonly SocialRig $rig;

    /** @var array<int, array{t: Transform3D, parts: array<string, Transform3D>, nod: float, hand: float, nodTime: float, handTime: float, headOn: bool, handOn: bool}> */
    private array $figures = [];

    public function __construct(HumanoidSpec $spec = new HumanoidSpec())
    {
        $this->rig = new SocialRig($spec);
    }

    public function update(World $world, float $dt): void
    {
        $driven = [];
        foreach ([Conversation::class, IdleLook::class] as $class) {
            foreach (array_keys($world->componentPool($class)) as $id) {
                $driven[$id] = true;
            }
        }
        ksort($driven);
        foreach (array_keys($driven) as $id) {
            if (!$world->isAlive($id) || $world->hasComponent($id, PosePlayer::class)) {
                unset($driven[$id]);
                continue;
            }
            $this->drive($world, $id, $dt);
        }

        // Figures that left their conversation: back to the stand pose, once.
        foreach (array_keys($this->figures) as $id) {
            if (!isset($driven[$id])) {
                $this->release($world, $id);
            }
        }
    }

    private function drive(World $world, int $id, float $dt): void
    {
        $root = $world->tryGetComponent($id, Transform3D::class);
        if (!$root instanceof Transform3D) {
            return;
        }
        $state = $this->figures[$id] ?? null;
        if ($state === null || $state['t'] !== $root) {
            $state = ['t' => $root, 'parts' => $this->parts($world, $root), 'nod' => 0.0, 'hand' => 0.0, 'nodTime' => 0.0, 'handTime' => 0.0, 'headOn' => false, 'handOn' => false];
        }

        $conversation = $world->tryGetComponent($id, Conversation::class);
        $look = $world->tryGetComponent($id, IdleLook::class);
        $yaw = $conversation instanceof Conversation ? $conversation->headYaw : ($look instanceof IdleLook ? $look->headYaw : 0.0);
        $gesture = $conversation instanceof Conversation ? $conversation->gesture : '';

        $step = self::EASE * $dt;
        $state['nod'] = self::approach($state['nod'], $gesture === ConversationBeat::NOD ? 1.0 : 0.0, $step);
        $state['hand'] = self::approach($state['hand'], $gesture === ConversationBeat::GESTURE ? 1.0 : 0.0, $step);
        $state['nodTime'] = $state['nod'] > 0.0 ? $state['nodTime'] + $dt : 0.0;
        $state['handTime'] = $state['hand'] > 0.0 ? $state['handTime'] + $dt : 0.0;

        $poses = [];
        if (abs($yaw) > 1e-4 || $state['nod'] > 0.0) {
            $pitch = $state['nod'] * self::NOD_ANGLE * sin(2.0 * M_PI * self::NOD_HZ * $state['nodTime']);
            $poses += $this->rig->head($yaw, $pitch);
            $state['headOn'] = true;
        } elseif ($state['headOn']) {
            $poses += $this->rig->headRest();
            $state['headOn'] = false;
        }
        if ($state['hand'] > 0.0) {
            $poses += $this->rig->hand($state['hand'], $state['handTime']);
            $state['handOn'] = true;
        } elseif ($state['handOn']) {
            $poses += $this->rig->handRest();
            $state['handOn'] = false;
        }
        $this->apply($state['parts'], $poses);
        self::writeSink($world, $id, $poses);
        $this->figures[$id] = $state;
    }

    private function release(World $world, int $id): void
    {
        $state = $this->figures[$id];
        unset($this->figures[$id]);
        if (!$world->isAlive($id)) {
            return;
        }
        $poses = ($state['headOn'] ? $this->rig->headRest() : []) + ($state['handOn'] ? $this->rig->handRest() : []);
        $this->apply($state['parts'], $poses);
        self::writeSink($world, $id, $poses);
    }
    /**
     * @param array<string, Transform3D> $parts
     * @param array<string, array{0: Vec3, 1: Quaternion}> $poses
     */
    private function apply(array $parts, array $poses): void
    {
        foreach ($poses as $name => [$position, $rotation]) {
            if (isset($parts[$name])) {
                $parts[$name]->position = $position;
                $parts[$name]->rotation = $rotation;
            }
        }
    }

    /** @param array<string, array{0: Vec3, 1: Quaternion}> $poses */
    private static function writeSink(World $world, int $id, array $poses): void
    {
        $sink = $world->tryGetComponent($id, SkinnedPartPoses::class);
        if ($sink instanceof SkinnedPartPoses && $poses !== []) {
            $sink->write($poses);
            $sink->cacheKey = null; // the pose is no longer the plain stride
        }
    }

    private static function approach(float $value, float $target, float $step): float
    {
        return $value < $target ? min($target, $value + $step) : max($target, $value - $step);
    }

    /** @return array<string, Transform3D> the parts this system writes, by part name */
    private function parts(World $world, Transform3D $root): array
    {
        $names = [...HumanoidLayout::HEAD_PARTS, 'Arm_0', 'Forearm_0', 'Hand_0'];
        $found = [];
        foreach ($root->childEntityIds as $childId) {
            $tag = $world->tryGetComponent($childId, NameTag::class);
            $transform = $world->tryGetComponent($childId, Transform3D::class);
            if (!$tag instanceof NameTag || !$transform instanceof Transform3D) {
                continue;
            }
            foreach ($names as $name) {
                if (str_ends_with($tag->name, "_{$name}")) {
                    $found[$name] = $transform;
                    break;
                }
            }
        }

        return $found;
    }
}
