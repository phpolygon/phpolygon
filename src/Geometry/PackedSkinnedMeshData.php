<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

/**
 * A {@see SkinnedMeshData} as byte strings: the {@see PackedMeshData} of its mesh plus the two
 * skin streams (4 joint indices as bytes and 4 float32 weights per vertex). Registered with
 * {@see SkinnedMeshRegistry::registerPacked()} it is uploaded as raw strings, so a dense
 * figure is never held as PHP arrays. Build it from strings (a generator in a worker, a
 * file) or once from arrays with {@see fromSkinnedMeshData()}.
 *
 * Joint indices are one byte: at most 256 joints.
 */
final readonly class PackedSkinnedMeshData
{
    public const int MAX_JOINTS = 256;

    /** Bytes per vertex of {@see gpuVertexBytes()}: position 3, normal 3, uv 2, joints 4, weights 4 floats. */
    public const int GPU_STRIDE = 64;

    /**
     * @param string $joints 4 bytes per vertex, each a joint index into $jointNames
     * @param string $weights 4 little-endian float32 per vertex
     * @param list<string> $jointNames Joint order of the palette
     * @param list<list<float>> $inverseBind One 16-float matrix per joint
     */
    public function __construct(
        public PackedMeshData $mesh,
        public string $joints,
        public string $weights,
        public array $jointNames,
        public array $inverseBind,
    ) {
        $n = $mesh->vertexCount;
        if (strlen($joints) !== $n * SkinnedMeshData::INFLUENCES || strlen($weights) !== $n * SkinnedMeshData::INFLUENCES * 4) {
            throw new \InvalidArgumentException('PackedSkinnedMeshData: need 4 joint bytes and 4 float32 weights per vertex');
        }
        if (count($inverseBind) !== count($jointNames)) {
            throw new \InvalidArgumentException('PackedSkinnedMeshData: one inverse bind matrix per joint');
        }
        if (count($jointNames) > self::MAX_JOINTS) {
            throw new \InvalidArgumentException('PackedSkinnedMeshData: at most ' . self::MAX_JOINTS . ' joints');
        }
        if ($joints !== '') {
            // The distinct bytes of the stream: no per-vertex loop for the range check.
            $used = count_chars($joints, 3);
            $max = ord($used[strlen($used) - 1]);
            if ($max >= count($jointNames)) {
                throw new \InvalidArgumentException("PackedSkinnedMeshData: joint index {$max} out of range");
            }
        }
    }

    public static function fromSkinnedMeshData(SkinnedMeshData $skin): self
    {
        if (count($skin->jointNames) > self::MAX_JOINTS) {
            throw new \InvalidArgumentException('PackedSkinnedMeshData: at most ' . self::MAX_JOINTS . ' joints');
        }
        $joints = '';
        foreach (array_chunk($skin->joints, 8192) as $chunk) {
            $joints .= pack('C*', ...$chunk);
        }
        $weights = '';
        foreach (array_chunk($skin->weights, 8192) as $chunk) {
            $weights .= pack('g*', ...$chunk);
        }

        return new self(PackedMeshData::fromMeshData($skin->mesh), $joints, $weights, $skin->jointNames, $skin->inverseBind);
    }

    /** The mesh as PHP arrays (the CPU skinning path). Expensive for big meshes. */
    public function toSkinnedMeshData(): SkinnedMeshData
    {
        $joints = $this->joints === '' ? false : unpack('C*', $this->joints);
        $weights = $this->weights === '' ? false : unpack('g*', $this->weights);
        /** @var list<int> $j */
        $j = $joints === false ? [] : array_values($joints);
        /** @var list<float> $w */
        $w = $weights === false ? [] : array_values($weights);

        return new SkinnedMeshData($this->mesh->toMeshData(), $j, $w, $this->jointNames, $this->inverseBind);
    }

    public function vertexCount(): int
    {
        return $this->mesh->vertexCount;
    }

    public function triangleCount(): int
    {
        return $this->mesh->triangleCount();
    }

    /** Bytes of the mesh container and the skin streams. */
    public function byteSize(): int
    {
        return $this->mesh->byteSize() + strlen($this->joints) + strlen($this->weights);
    }

    /**
     * The vertices as the renderer's skinned layout wants them ({@see GPU_STRIDE} bytes each):
     * position, normal (up when the mesh has none), uv (0 when none), joint indices and weights
     * as float32. Assembled by copying byte slices; the indices are
     * {@see PackedMeshData::gpuIndexBytes()}.
     */
    public function gpuVertexBytes(): string
    {
        $n = $this->mesh->vertexCount;
        $index = [];
        for ($j = 0; $j < self::MAX_JOINTS; $j++) {
            $index[chr($j)] = pack('g', (float) $j);
        }
        $up = pack('g3', 0.0, 1.0, 0.0);
        $noUv = pack('g2', 0.0, 0.0);
        $positions = $this->mesh->positions;
        $normals = $this->mesh->normals;
        $uvs = $this->mesh->uvs;
        $out = '';
        for ($v = 0; $v < $n; $v++) {
            $o = $v * 4;
            $out .= substr($positions, $v * 12, 12)
                . ($normals === '' ? $up : substr($normals, $v * 12, 12))
                . ($uvs === '' ? $noUv : substr($uvs, $v * 8, 8))
                . $index[$this->joints[$o]] . $index[$this->joints[$o + 1]] . $index[$this->joints[$o + 2]] . $index[$this->joints[$o + 3]]
                . substr($this->weights, $v * 16, 16);
        }

        return $out;
    }
}
