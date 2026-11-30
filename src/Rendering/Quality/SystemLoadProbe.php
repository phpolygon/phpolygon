<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Quality;

/**
 * How busy the machine is with work other than this process, for the calibration's load check: a frame time
 * measured while another program saturates the CPU or the GPU says nothing about the hardware, and the tuner
 * would pick a profile far below what the machine can do.
 */
interface SystemLoadProbe
{
    /**
     * Highest utilisation of CPU and GPU, 0.0 (idle) .. 1.0 (saturated), or null when the load cannot be read
     * on this machine (the calibration then trusts its measurement). May block for a second or two.
     */
    public function busy(): ?float;

    /**
     * Seconds to wait after the benchmark's last frame before {@see busy()} says something about OTHER work: a GPU
     * utilisation counter averages over a trailing window that still holds the benchmark's own frames. 0 = no wait.
     */
    public function settleSeconds(): float;
}
