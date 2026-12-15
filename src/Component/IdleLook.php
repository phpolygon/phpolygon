<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;

/**
 * A figure that stands still and looks around: its body yaw wanders slowly within `$range` of the heading it stands
 * in, and its head wanders further and faster within `$headRange`. Deterministic: the wander is a function of `$seed`
 * and the elapsed time, so two figures with different seeds never look the same way together and a replay matches.
 *
 * Runtime state only (like {@see FigureFacing}), attached by whoever builds the figure. Driven by
 * {@see \PHPolygon\System\IdleSocialSystem}, which writes the body yaw to the {@see Transform3D} (turn it off with
 * `$driveBody = false` to read `$yaw` and `$headYaw` yourself) and leaves a figure alone while it has a
 * {@see Conversation} or `$enabled` is false. Yaw is a world heading: 0 looks along +Z, pi/2 along +X.
 *
 * The head offset is relative to the body: feed `$headYaw` to the rig's head joint (the engine knows no joint names).
 */
class IdleLook extends AbstractComponent
{
    /** Seconds spent on one body heading before the next one is picked. */
    public float $period = 6.0;

    /** Seconds spent on one head heading. */
    public float $headPeriod = 2.5;

    /** How far the body wanders from the base heading, radians (each side). */
    public float $range = 0.5;

    /** How far the head wanders from the body, radians (each side). */
    public float $headRange = 0.7;

    /** Fastest body turn, radians per second; the head turns twice as fast. */
    public float $turnSpeed = 0.6;

    public bool $enabled = true;

    public bool $driveBody = true;

    /** Heading the wander is centred on; null = the heading the figure has when the system first sees it. */
    public ?float $baseYaw = null;

    /** Current body heading. */
    public float $yaw = 0.0;

    /** Current head heading relative to the body. */
    public float $headYaw = 0.0;

    /** Seconds this component has been driven. */
    public float $time = 0.0;

    public function __construct(public int $seed = 0, float $range = 0.5, float $headRange = 0.7, float $period = 6.0)
    {
        $this->range = $range;
        $this->headRange = $headRange;
        $this->period = $period;
    }
}
