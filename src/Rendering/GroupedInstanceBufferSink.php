<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/**
 * An {@see InstanceBufferSink} that packs the buffers of one group (a cell) into
 * shared GPU buffers instead of one GPU buffer per key: a GPU buffer has a
 * placement granularity (64 KB on D3D12), so thousands of small per-batch buffers
 * waste memory and creation time.
 *
 * What changes for {@see CellInstanceBuffers}, which checks for this interface:
 *  - it names the group of a key once ({@see assignGroup()}) before the first write;
 *  - a buffer that outgrows its capacity is written WHOLE (offset 0, all bytes) with
 *    the new capacity, because the sink may relocate it and does not keep a copy of
 *    the bytes to move; the plain contract (grow in place, bytes preserved) does not hold;
 *  - removing a cell calls {@see releaseGroup()} once.
 */
interface GroupedInstanceBufferSink extends InstanceBufferSink
{
    /** Put $key into $group. Called before the first {@see write()} of the key. */
    public function assignGroup(string $key, string $group): void;

    /** Free every buffer of the group (and its keys). */
    public function releaseGroup(string $group): void;
}
