<?php

declare(strict_types=1);

namespace PHPolygon\Streaming;

/**
 * A snapshot of a streamer for a HUD or a log line: what is resident, what is on its way, what it cost, and running totals
 * since the streamer was made.
 *
 * `residentBytes` is an ESTIMATE: the sum of the sizes the streamer's `sizeOf` reported for the results it installed (by
 * default the lengths of the strings in them). It is what the upload budget was charged, not what the process holds: PHP
 * arrays made from a packed mesh, GPU buffers and the renderer's own copies are not in it.
 */
final readonly class StreamStats
{
    public function __construct(
        public int $epoch,
        public int $wanted,
        public int $resident,
        public int $residentBytes,
        public int $inFlight,
        public int $ready,
        public int $installing,
        public int $requestedTotal,
        public int $appliedTotal,
        public int $evictedTotal,
        public int $droppedTotal,
        public int $failedTotal,
        public int $appliedBytesTotal,
        /** Nanoseconds of the last update() call. */
        public int $lastFrameNs,
        /** Bytes the last update() installed. */
        public int $lastFrameBytes,
    ) {}

    /** One line: `cells 25/25 resident (14.2 MB est.) | 0 in flight, 0 ready | totals 31 req 31 app 6 evi 0 drop 0 fail | last 0.4 ms`. */
    public function line(): string
    {
        return sprintf(
            'cells %d/%d resident (%.1f MB est.) | %d in flight, %d ready, %d installing | totals %d req %d app %d evi %d drop %d fail | last %.2f ms %.1f KB',
            $this->resident,
            $this->wanted,
            $this->residentBytes / 1048576,
            $this->inFlight,
            $this->ready,
            $this->installing,
            $this->requestedTotal,
            $this->appliedTotal,
            $this->evictedTotal,
            $this->droppedTotal,
            $this->failedTotal,
            $this->lastFrameNs / 1e6,
            $this->lastFrameBytes / 1024,
        );
    }
}
