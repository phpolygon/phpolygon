<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\World;
use PHPolygon\Social\ConversationTimeline;

/**
 * Half of a conversation between two standing figures. {@see self::start()} puts one on each; the two share a
 * {@see ConversationTimeline}, so who speaks and when they gesture is the same for both. While it lasts
 * {@see \PHPolygon\System\IdleSocialSystem} turns both bodies to each other (head first), and says what each does: the outputs
 * `$speaking`, `$gesture` ('' | 'gesture' | 'nod') and `$headYaw`. If the figure has a {@see PosePlayer} it also plays
 * the clips named here: the engine has no clip names, the game registers them and passes them in.
 *
 * Runtime state only (not serialised), like {@see FigureFacing}. Yaw is a world heading: 0 looks along +Z.
 */
class Conversation extends AbstractComponent
{
    /** The other figure's entity id. */
    public int $partnerId = 0;

    /** 0 or 1: which of the two this is (the timeline's `speaker` is one of them). */
    public int $participant = 0;

    /** Shared by both halves. */
    public ConversationTimeline $timeline;

    /** Shared by both halves: seconds since the conversation began (advanced by the system once per tick, by participant 0). */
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

    /** Fastest body turn toward the partner, radians per second. */
    public float $turnSpeed = 2.0;

    /** Turn the body to face the partner by writing the Transform3D (false = only the outputs). */
    public bool $driveBody = true;

    /** Furthest the head leads the body when looking at the partner, radians. */
    public float $headLimit = 1.0;

    // Outputs ---------------------------------------------------------------------------------------------

    public bool $speaking = false;

    /** '' | 'gesture' | 'nod'. */
    public string $gesture = '';

    /** Head heading relative to the body, radians. */
    public float $headYaw = 0.0;

    /** Current body heading, set by the system. */
    public ?float $yaw = null;

    /** Last clip asked of the player (to ask once per change). */
    public string $playing = '';

    /** Last gesture start seen, so the same slot is not restarted every tick. */
    public int $lastTurn = -1;

    public int $lastVariant = -1;

    /**
     * Start a conversation between figures $a and $b (both need a Transform3D; a PosePlayer is optional). Returns the
     * two halves, `$a`'s first; configure clips and speeds on them right away. Two halves already on either figure
     * are replaced.
     *
     * @return array{0: self, 1: self}
     */
    public static function start(World $world, int $a, int $b, int $seed, ?ConversationTimeline $timeline = null): array
    {
        $timeline ??= new ConversationTimeline($seed);
        $clock = new ConversationClock();
        $halves = [];
        foreach ([[$a, $b, 0], [$b, $a, 1]] as [$id, $partner, $participant]) {
            $half = new self();
            $half->partnerId = $partner;
            $half->participant = $participant;
            $half->timeline = $timeline;
            $half->clock = $clock;
            if ($world->hasComponent($id, self::class)) {
                $world->detachComponent($id, self::class);
            }
            $world->attachComponent($id, $half);
            $halves[$participant] = $half;
        }

        return [$halves[0], $halves[1]];
    }

    /** End the conversation of figure $id and of its partner. The figures stay turned as they are. */
    public static function stop(World $world, int $id): void
    {
        $half = $world->tryGetComponent($id, self::class);
        if (!$half instanceof self) {
            return;
        }
        $partner = $half->partnerId;
        $world->detachComponent($id, self::class);
        if ($world->isAlive($partner) && $world->hasComponent($partner, self::class)) {
            $world->detachComponent($partner, self::class);
        }
    }
}
