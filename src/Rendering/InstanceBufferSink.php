<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Rendering\Command\DrawMeshInstanced;

/**
 * Where {@see CellInstanceBuffers} puts bytes that must stay resident on the
 * GPU between frames: one growable byte buffer per key, written in ranges, and
 * the draw command that reads it. {@see VioInstanceBufferSink} is the php-vio
 * implementation (`vio_instance_buffer`, created by
 * {@see VioRenderer3D::createInstanceBufferSink()}, null where php-vio lacks it).
 * Without a sink {@see CellInstanceBuffers} emits ordinary packed commands.
 */
interface InstanceBufferSink
{
    /**
     * Make bytes `[$byteOffset, $byteOffset + strlen($bytes))` of the buffer for
     * $key equal $bytes, creating it or growing it to at least $capacityBytes.
     */
    public function write(string $key, int $byteOffset, string $bytes, int $capacityBytes): void;

    /** Free the buffer for $key. */
    public function release(string $key): void;

    /**
     * The command that draws the first $count instances of the buffer for
     * $key, or null when the sink cannot draw it (the buffer is skipped this frame).
     * $packed is the same `$count * 64` bytes as a string (the caller's admitted
     * snapshot, shared not copied): a sink may attach it so paths that cannot read
     * the GPU buffer still see the instances; it may ignore it.
     */
    public function drawCommand(string $key, string $meshId, string $materialId, int $count, ?BatchBounds $bounds, string $packed = ''): ?DrawMeshInstanced;
}
