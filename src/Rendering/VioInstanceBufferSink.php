<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Rendering\Command\DrawMeshInstanced;

/**
 * {@see InstanceBufferSink} on php-vio persistent instance buffers
 * (`vio_instance_buffer`, `vio_instance_buffer_update`,
 * `vio_draw_instanced_buffer`): the instance matrices of a resident cell live
 * on the GPU and are not copied again per draw or per frame (`vio_draw_instanced`
 * copies the bytes of every call; measured by php-vio: -41 % shadow submit,
 * -45 % opaque submit with persistent buffers, RTX 2080).
 *
 * ## Layout
 *
 * One GPU buffer per CELL (group), not per (mesh, material): a GPU buffer has a
 * placement granularity (64 KB on D3D12), and thousands of 1-2 KB buffers waste
 * VRAM and creation time. The batches of a cell are laid out back to back in a
 * chunk and addressed by `first_instance` / `instance_count`. A chunk is
 * `max($minChunkBytes, first slot)` bytes; when the next slot does not fit a
 * further chunk is opened (nothing already uploaded moves). A batch that
 * outgrows its slot ({@see CellInstanceBuffers} then writes it whole) gets a
 * new slot at the end; the old slot stays as a hole until the cell is released.
 *
 * ## Lifetime
 *
 * {@see releaseGroup()} (what {@see CellInstanceBuffers::removeCell()} calls)
 * drops the cell's `VioInstanceBuffer` objects; php-vio frees the GPU memory
 * once the frames in flight are done. A {@see DrawMeshInstanced} command holds
 * its chunk by reference, so a command kept past the release keeps it alive.
 *
 * ## Ordering
 *
 * On D3D11 / D3D12 an update is ordered before the frame being recorded: write
 * before the frame (what {@see CellInstanceBuffers::commands()} does) and do not
 * expect a draw recorded earlier in the same frame to see the new bytes. Single
 * updates are split at {@see UPDATE_SPLIT_BYTES} (php-vio: above 8 MB an update
 * allocates a staging resource).
 *
 * Build it through {@see VioRenderer3D::createInstanceBufferSink()}, which
 * returns null when php-vio has no `vio_instance_buffer`.
 */
final class VioInstanceBufferSink implements GroupedInstanceBufferSink
{
    public const int MATRIX_BYTES = 64;

    /** Largest single `vio_instance_buffer_update` (php-vio keeps updates up to 8 MB on its upload ring). */
    public const int UPDATE_SPLIT_BYTES = 4 * 1024 * 1024;

    /** @var array<string, string> key => group */
    private array $keyGroup = [];

    /** @var array<string, array{0: int, 1: int, 2: int}> key => [chunk id, base byte, capacity bytes] */
    private array $slots = [];

    /** @var array<string, array<int, array{0: \VioInstanceBuffer, 1: int, 2: int}>> group => chunk id => [VioInstanceBuffer, capacity, used] */
    private array $chunks = [];

    private int $nextChunk = 0;

    private int $uploadedBytes = 0;

    /** @param int $minChunkBytes size of a cell's first chunk when its first batch is smaller (multiple of 64) */
    public function __construct(
        private readonly \VioContext $ctx,
        private readonly int $minChunkBytes = 262144,
    ) {}

    /** Whether the loaded php-vio has persistent instance buffers. */
    public static function available(): bool
    {
        return function_exists('vio_instance_buffer')
            && function_exists('vio_instance_buffer_update')
            && function_exists('vio_draw_instanced_buffer');
    }

    public function assignGroup(string $key, string $group): void
    {
        $this->keyGroup[$key] = $group;
    }

    public function write(string $key, int $byteOffset, string $bytes, int $capacityBytes): void
    {
        $len = strlen($bytes);
        if ($len === 0) {
            return;
        }
        $slot = $this->slots[$key] ?? null;
        if ($slot === null || $capacityBytes > $slot[2]) {
            if ($slot !== null && $byteOffset !== 0) {
                throw new \LogicException("VioInstanceBufferSink: '{$key}' outgrew its slot and must be written whole from offset 0.");
            }
            $slot = $this->allocate($key, max($capacityBytes, $byteOffset + $len));
            if ($slot === null) {
                return;
            }
        }
        [$chunkId, $base] = $slot;
        $buf = $this->chunks[$this->keyGroup[$key] ?? $key][$chunkId][0] ?? null;
        if ($buf === null) {
            return;
        }
        for ($done = 0; $done < $len; $done += self::UPDATE_SPLIT_BYTES) {
            $part = $len <= self::UPDATE_SPLIT_BYTES ? $bytes : substr($bytes, $done, self::UPDATE_SPLIT_BYTES);
            vio_instance_buffer_update($buf, $part, $base + $byteOffset + $done);
            $this->uploadedBytes += strlen($part);
        }
    }

    public function release(string $key): void
    {
        unset($this->slots[$key], $this->keyGroup[$key]);
    }

    public function releaseGroup(string $group): void
    {
        unset($this->chunks[$group]);
        foreach ($this->keyGroup as $key => $g) {
            if ($g === $group) {
                unset($this->keyGroup[$key], $this->slots[$key]);
            }
        }
    }

    public function drawCommand(string $key, string $meshId, string $materialId, int $count, ?BatchBounds $bounds, string $packed = ''): ?DrawMeshInstanced
    {
        $slot = $this->slots[$key] ?? null;
        $buf = $slot === null ? null : ($this->chunks[$this->keyGroup[$key] ?? $key][$slot[0]][0] ?? null);
        if ($slot === null || $buf === null || $count * self::MATRIX_BYTES > $slot[2]) {
            return null;
        }

        return DrawMeshInstanced::fromInstanceBuffer($meshId, $materialId, $buf, $count, intdiv($slot[1], self::MATRIX_BYTES), $packed, $bounds, $key);
    }

    /**
     * Groups, chunks and bytes held, and the bytes sent to the GPU so far.
     *
     * @return array{groups: int, chunks: int, slots: int, chunkBytes: int, usedBytes: int, uploadedBytes: int}
     */
    public function stats(): array
    {
        $chunks = 0;
        $capacity = 0;
        $used = 0;
        foreach ($this->chunks as $perGroup) {
            foreach ($perGroup as [, $cap, $u]) {
                $chunks++;
                $capacity += $cap;
                $used += $u;
            }
        }

        return ['groups' => count($this->chunks), 'chunks' => $chunks, 'slots' => count($this->slots), 'chunkBytes' => $capacity, 'usedBytes' => $used, 'uploadedBytes' => $this->uploadedBytes];
    }

    /** @return array{0: int, 1: int, 2: int}|null */
    private function allocate(string $key, int $capacityBytes): ?array
    {
        $cap = intdiv($capacityBytes + self::MATRIX_BYTES - 1, self::MATRIX_BYTES) * self::MATRIX_BYTES;
        $group = $this->keyGroup[$key] ??= $key;
        $chunkId = array_key_last($this->chunks[$group] ?? []);
        if ($chunkId === null || $this->chunks[$group][$chunkId][1] - $this->chunks[$group][$chunkId][2] < $cap) {
            $size = max($cap, $this->minChunkBytes);
            // The tail starts zeroed (php-vio): the capacity is reserved, the bytes follow by update.
            $buf = vio_instance_buffer($this->ctx, str_repeat("\0", self::MATRIX_BYTES), $size);
            if ($buf === false) {
                return null;
            }
            $chunkId = $this->nextChunk++;
            $this->chunks[$group][$chunkId] = [$buf, $size, 0];
        }
        $base = $this->chunks[$group][$chunkId][2];
        $this->chunks[$group][$chunkId][2] += $cap;

        return $this->slots[$key] = [$chunkId, $base, $cap];
    }
}
