<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/** The course of an {@see EmissionFlicker} over one cycle. */
enum FlickerWaveform: int
{
    /** A soft, regular pulse. */
    case Sine = 0;

    /** On and off with short soft edges: a blinking lamp. */
    case Square = 1;

    /** Irregular, a new random level `$hz` times a second, gliding between: a tired tube, a fire, a shaky wire. */
    case Noise = 2;
}
