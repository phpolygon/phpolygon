<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\World;
use PHPolygon\Social\ConversationTimeline;

/**
 * One figure's part in a conversation of two or more standing figures. {@see self::start()} (a pair) and
 * {@see self::startGroup()} put one on each figure; all share a {@see ConversationTimeline}, so who speaks and when they
 * gesture is the same for all. While it lasts {@see \PHPolygon\System\IdleSocialSystem} turns the bodies (head first):
 * listeners to the speaker, the speaker to the middle of the others; and says what each does: the outputs `$speaking`,
 * `$gesture` ('' | 'gesture' | 'nod') and `$headYaw`. If the figure has a {@see PosePlayer} it also plays the clips named
 * here; without one, {@see \PHPolygon\System\HumanoidSocialRigSystem} moves a humanoid's head and right hand from the
 * same outputs. The engine has no clip names, the game registers them and passes them in.
 *
 * With `$gatherDistance` > 0 a figure first walks up to the others until it is that close to the nearest one
 * (`$walkSpeed`, through its {@see NavMeshAgent::$currentVelocity} so the walk animation runs); the course starts when
 * everyone has arrived.
 *
 * Runtime state only (not serialised), like {@see FigureFacing}. Yaw is a world heading: 0 looks along +Z.
 */
class Conversation extends AbstractComponent
{
    /** The first other figure's entity id (the partner of a pair). */
    public int $partnerId = 0;

    /** Index of this figure in {@see $members} (the timeline's `speaker` is such an index). */
    public int $participant = 0;

    /**
     * Entity ids of all participants, by index.
     *
     * @var list<int>
     */
    public array $members = [];

    /** Shared by all halves. */
    public ConversationTimeline $timeline;

    /** Shared by all halves: seconds since the conversation began (advanced by the system once per tick). */
    public ConversationClock $clock;

    /** @var list<string> One-shot clips for the speaker's gesture (picked by the beat's variant). */
    public array $gestureClips = [];

    /** @var list<string> One-shot clips for the listener's nod. */
    public array $nodClips = [];

    /** Looping clip while talking without a gesture ('' = leave the player alone). */
    public string $speakClip = '';

    /** Looping clip while listening. */
    public string $listenClip = '';

    /** Fade between clips, seconds. */
    public float $blend = 0.25;

    /** Fastest body turn toward the one looked at, radians per second. */
    public float $turnSpeed = 2.0;

    /** Turn the body to face the others by writing the Transform3D (false = only the outputs). */
    public bool $driveBody = true;

    /** Furthest the head leads the body when looking at the one it faces, radians. */
    public float $headLimit = 1.0;

    /** Walk up to the others until this close to the nearest one, metres (0 = stay where the figure stands). */
    public float $gatherDistance = 0.0;

    /** Speed of that walk, metres per second. */
    public float $walkSpeed = 1.2;

    // Outputs ---------------------------------------------------------------------------------------------

    public bool $speaking = false;

    /** '' | 'gesture' | 'nod'. */
    public string $gesture = '';

    /** Head heading relative to the body, radians. */
    public float $headYaw = 0.0;

    /** Current body heading, set by the system. */
    public ?float $yaw = null;

    /** True while the figure is still walking up to the others. */
    public bool $walking = false;

    /** Last clip asked of the player (to ask once per change). */
    public string $playing = '';

    /** Last gesture start seen, so the same slot is not restarted every tick. */
    public int $lastTurn = -1;

    public int $lastVariant = -1;

    /**
     * Start a conversation between figures $a and $b (both need a Transform3D; a PosePlayer is optional). Returns the
     * two halves, `$a`'s first; configure clips and speeds on them right away. Halves already on either figure are replaced.
     *
     * @return array{0: self, 1: self}
     */
    public static function start(World $world, int $a, int $b, int $seed, ?ConversationTimeline $timeline = null): array
    {
        $halves = self::startGroup($world, [$a, $b], $seed, $timeline);

        return [$halves[0], $halves[1]];
    }

    /**
     * Start a conversation of two or more figures. Returns the halves in the order of $ids (the timeline's speaker index).
     * A timeline given must have been made for as many participants.
     *
     * @param list<int> $ids
     * @return list<self>
     */
    public static function startGroup(World $world, array $ids, int $seed, ?ConversationTimeline $timeline = null): array
    {
        $ids = array_values(array_unique($ids));
        if (count($ids) < 2) {
            throw new \InvalidArgumentException('A conversation needs at least two figures.');
        }
        $timeline ??= new ConversationTimeline($seed, participants: count($ids));
        if ($timeline->participants !== count($ids)) {
            throw new \InvalidArgumentException('The timeline is made for ' . $timeline->participants . ' participants, not ' . count($ids) . '.');
        }
        $clock = new ConversationClock();
        $halves = [];
        foreach ($ids as $index => $id) {
            $half = new self();
            $half->members = $ids;
            $half->participant = $index;
            $half->partnerId = $ids[$index === 0 ? 1 : 0];
            $half->timeline = $timeline;
            $half->clock = $clock;
            if ($world->hasComponent($id, self::class)) {
                $world->detachComponent($id, self::class);
            }
            $world->attachComponent($id, $half);
            $halves[] = $half;
        }

        return $halves;
    }

    /** End the conversation of figure $id and of everyone in it. The figures stay turned as they are. */
    public static function stop(World $world, int $id): void
    {
        $half = $world->tryGetComponent($id, self::class);
        if (!$half instanceof self) {
            return;
        }
        foreach ($half->members as $member) {
            if ($world->isAlive($member) && $world->hasComponent($member, self::class)) {
                $world->detachComponent($member, self::class);
            }
        }
    }
}
