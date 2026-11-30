<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Command;

use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\BatchBounds;

/**
 * Instanced draw command with three equally-valid storage modes:
 *
 *   - **Mat4 mode** (default): pass `Mat4[]` via $matrices. Convenient
 *     for game-code call sites that already build matrices via
 *     `Mat4::trs(...)` and can hand them in directly. Backends call
 *     `$mat->toArray()` per instance to flatten into the GPU buffer.
 *
 *   - **Flat mode**: build the command via {@see flat()} and pass a
 *     pre-flattened `float[]` of length `instanceCount * 16`
 *     (column-major). The renderer skips the per-instance flattening
 *     loop and uploads the buffer directly. ~6x fewer per-particle
 *     allocations - use it for hot paths like particle systems and
 *     dense building districts.
 *
 *   - **Packed mode**: build the command via {@see packed()} and pass a
 *     raw little-endian f32 byte string of length `instanceCount * 16 * 4`
 *     (column-major). This is the mode a GPU compute pass emits: the
 *     matrices are read back from a storage buffer as raw bytes and handed
 *     straight to `vio_draw_instanced()` with no PHP-array roundtrip. On
 *     the vio backend the bytes are forwarded verbatim; other backends
 *     unpack once per draw via {@see flatMatricesResolved()} and fall back
 *     to the flat path.
 *
 * All three modes feed the same GPU pipeline. Backends inspect
 * {@see hasFlatMatrices()} / {@see hasPackedMatrices()} once per draw to
 * decide which buffer to read.
 *
 * **Visibility** is the renderer's job: a batch whose bounding sphere lies
 * outside the view is not drawn, and one that cannot reach a shadow map stays
 * out of the shadow pass ({@see \PHPolygon\Rendering\InstancedBatchCuller}).
 * The sphere is derived from the matrices and the mesh; {@see $bounds} only
 * overrides it.
 */
readonly class DrawMeshInstanced
{
    /**
     * @param Mat4[]  $matrices       Mat4 mode: one instance per Mat4.
     *                                Empty when {@see hasFlatMatrices()} is true.
     * @param bool    $isStatic       When true, the renderer caches the
     *                                instance buffer on first upload and
     *                                skips re-upload on subsequent frames.
     * @param int     $instanceCount  Number of instances. -1 (default) means
     *                                "use count($matrices)" - the canonical
     *                                value for Mat4 mode. In flat / packed
     *                                mode this is the authoritative count and
     *                                the buffer length must equal
     *                                $instanceCount * 16 (floats) resp.
     *                                $instanceCount * 16 * 4 (bytes).
     * @param float[] $flatMatrices   Flat mode: pre-flattened column-major
     *                                float buffer. Empty in Mat4 / packed mode.
     * @param string  $packedMatrices Packed mode: raw f32 byte string
     *                                (column-major). Empty in Mat4 / flat mode.
     * @param object|null $storageBuffer Storage-buffer mode: a GPU-resident
     *                                instance-matrix SSBO (a vio VioBuffer,
     *                                typed as object to keep this command
     *                                backend-agnostic) that the vertex shader
     *                                reads via gl_InstanceIndex — the
     *                                readback-free path. Only the vio backend
     *                                (with VIO_FEATURE_VERTEX_STORAGE) honours
     *                                it; it is only ever emitted there. Null in
     *                                every other mode.
     * @param object|null $indirectArgs Storage-buffer mode only: a GPU-resident
     *                                draw-argument buffer (a vio VioBuffer created
     *                                with ['indirect' => true]) holding
     *                                {indexCount, instanceCount, firstIndex,
     *                                baseVertex, firstInstance} records that the
     *                                compute pass wrote alongside the matrices.
     *                                The renderer then issues vio_draw_indirect()
     *                                and the culled / compacted instance count
     *                                never crosses the bus; $instanceCount is only
     *                                the fallback when the backend lacks
     *                                VIO_FEATURE_INDIRECT_DRAW.
     * @param int     $indirectMaxDraws Number of consecutive argument records to
     *                                issue (>= 1); one per LOD / sub-mesh.
     * @param string|null $staticKey  Static mode only: the caller's identity for
     *                                this batch in the renderer's static instance
     *                                cache. Two static batches that share mesh and
     *                                material need distinct keys (e.g. the owning
     *                                entity + group); null derives the key from
     *                                mesh, shader and material. A changed batch is
     *                                re-uploaded under the same key when its
     *                                instance count or first/last matrix differ;
     *                                anything subtler needs
     *                                VioRenderer3D::invalidateStaticInstances().
     * @param bool    $castShadows    False keeps the batch out of the shadow
     *                                pass (like DrawMesh::$castShadows).
     * @param BatchBounds|null $bounds World-space sphere around the whole batch.
     *                                Null (default): the renderer derives it from
     *                                the matrices and the mesh - nothing to pass.
     *                                Give one for a storage-buffer batch (its
     *                                matrices never reach PHP, so without a bound
     *                                it is never culled), for a bound the caller
     *                                already knows, or BatchBounds::unbounded()
     *                                to keep the batch drawn from every viewpoint.
     *                                It must enclose every instance including
     *                                vertex animation.
     */
    public function __construct(
        public string $meshId,
        public string $materialId,
        public array $matrices,
        public bool $isStatic = false,
        public int $instanceCount = -1,
        public array $flatMatrices = [],
        public string $packedMatrices = '',
        public ?object $storageBuffer = null,
        public ?object $indirectArgs = null,
        public int $indirectMaxDraws = 1,
        public ?string $staticKey = null,
        public bool $castShadows = true,
        /**
         * Per-instance albedo texture ids (one per instance, null = the material's own),
         * shader plan 10.1. With GraphicsSettings::$bindlessMaterials on a backend with
         * bindless textures the batch stays one draw; otherwise it is split into one
         * draw per texture.
         *
         * @var list<?string>
         */
        public array $albedoTextures = [],
        public ?BatchBounds $bounds = null,
        /**
         * Persistent-buffer mode: a GPU-resident instance buffer (a vio
         * `VioInstanceBuffer`, typed object to keep the command backend-agnostic)
         * that already holds this batch at instances `[$firstInstance,
         * $firstInstance + $instanceCount)`. The vio backend draws from it with no
         * per-frame upload; {@see $packedMatrices} still carries the same bytes
         * (a shared string, no copy) for every consumer that needs them - culling,
         * the other backends, paths that cannot read a buffer.
         */
        public ?object $instanceBuffer = null,
        public int $firstInstance = 0,
        /**
         * True: the batch exists for the shadow passes only - a massing proxy that
         * stands in for geometry the camera sees in another form (a block for a
         * building that is drawn as a facade, a cheap hull for a crowd). Every other
         * pass skips it: camera, G-buffer, prepass, mirrors, minimap, ray-traced
         * scene. Unlike {@see DrawMesh::$shadowOnly}, which a mirror still draws (the
         * hidden body), this is shadow-only without exception. $castShadows must stay true.
         */
        public bool $shadowOnly = false,
        /**
         * Cast a shadow only while the batch is within this many metres of the shadow
         * camera - the nearest point of its bounding sphere counts; 0 (default) = no
         * limit. The whole batch goes or stays, so split a batch by distance when
         * the limit should cut inside it.
         */
        public float $shadowMaxDistance = 0.0,
        /**
         * Caster class (a game-chosen id, 0 = none); see {@see DrawMesh::$shadowClass}.
         */
        public int $shadowClass = 0,
        /**
         * The batch does not change (same $staticKey, count and matrices - the same array or
         * the same Mat4 objects): with ShadowCascades::$staticCache it is rendered into the cached
         * static shadow map of each cascade instead of every frame. A batch that does change is
         * noticed when its matrices are no longer identical to those of the last frame, or
         * after VioRenderer3D::invalidateStaticShadows(). Ignored without the cache.
         */
        public bool $shadowStatic = false,
    ) {}

    /**
     * Build a flat-mode command. Use this from hot loops (particles,
     * thousands of instances) where allocating one Mat4 per instance is
     * the dominant cost. The buffer must be column-major and
     * `$instanceCount * 16` floats long. `$castShadows` false keeps the
     * batch out of the shadow pass (distant LODs, small props).
     *
     * @param float[] $flatMatrices
     */
    public static function flat(
        string $meshId,
        string $materialId,
        array $flatMatrices,
        int $instanceCount,
        bool $isStatic = false,
        ?string $staticKey = null,
        bool $castShadows = true,
        ?BatchBounds $bounds = null,
        bool $shadowOnly = false,
        float $shadowMaxDistance = 0.0,
        int $shadowClass = 0,
        bool $shadowStatic = false,
    ): self {
        return new self(
            meshId: $meshId,
            materialId: $materialId,
            matrices: [],
            isStatic: $isStatic,
            instanceCount: $instanceCount,
            flatMatrices: $flatMatrices,
            staticKey: $staticKey,
            castShadows: $castShadows,
            bounds: $bounds,
            shadowOnly: $shadowOnly,
            shadowMaxDistance: $shadowMaxDistance,
            shadowClass: $shadowClass,
            shadowStatic: $shadowStatic,
        );
    }

    /**
     * Build a packed-mode command. Use this when the instance matrices
     * already exist as a raw f32 byte buffer - typically the verbatim
     * readback of a GPU compute pass (see {@see \PHPolygon\System\GpuParticleBaker}).
     * The bytes are column-major and must be `$instanceCount * 16 * 4` long.
     * On the vio backend they are forwarded to `vio_draw_instanced()`
     * without an unpack/repack roundtrip.
     */
    public static function packed(
        string $meshId,
        string $materialId,
        string $packedMatrices,
        int $instanceCount,
        bool $isStatic = false,
        ?BatchBounds $bounds = null,
    ): self {
        return new self(
            meshId: $meshId,
            materialId: $materialId,
            matrices: [],
            isStatic: $isStatic,
            instanceCount: $instanceCount,
            flatMatrices: [],
            packedMatrices: $packedMatrices,
            bounds: $bounds,
        );
    }

    /**
     * Build a storage-buffer-mode command (the readback-free path). The
     * instance matrices are a GPU-resident SSBO written by a compute pass; the
     * vertex shader reads them via gl_InstanceIndex, so nothing crosses the
     * PHP<->GPU bus. Emitted only on the vio backend when
     * VIO_FEATURE_VERTEX_STORAGE is available (see {@see \PHPolygon\System\GpuParticleBaker}).
     *
     * With $indirectArgs the draw becomes GPU-driven (php-vio >= 2.17,
     * VIO_FEATURE_INDIRECT_DRAW): the same compute pass writes the instance count
     * into the argument buffer and the renderer calls vio_draw_indirect(), so a
     * culling / compaction kernel decides how much is drawn without a readback.
     * $instanceCount stays the honest upper bound the fallback draw uses.
     *
     * @param object $storageBuffer a vio VioBuffer (typed object here to keep
     *                              the command backend-agnostic)
     * @param object|null $indirectArgs a vio VioBuffer of draw-argument records
     *                              (see the constructor), or null for a plain
     *                              storage-buffer draw
     */
    public static function fromStorageBuffer(
        string $meshId,
        string $materialId,
        object $storageBuffer,
        int $instanceCount,
        bool $isStatic = false,
        ?object $indirectArgs = null,
        int $indirectMaxDraws = 1,
        ?BatchBounds $bounds = null,
    ): self {
        return new self(
            meshId: $meshId,
            materialId: $materialId,
            matrices: [],
            isStatic: $isStatic,
            instanceCount: $instanceCount,
            flatMatrices: [],
            packedMatrices: '',
            storageBuffer: $storageBuffer,
            indirectArgs: $indirectArgs,
            indirectMaxDraws: max(1, $indirectMaxDraws),
            bounds: $bounds,
        );
    }

    /**
     * Build a persistent-buffer command: $buffer (a vio VioInstanceBuffer) holds
     * the batch at `[$firstInstance, $firstInstance + $instanceCount)`, and
     * $packedMatrices is the same `$instanceCount * 64` bytes for every path that
     * cannot read the buffer (see the constructor). Never static.
     */
    public static function fromInstanceBuffer(
        string $meshId,
        string $materialId,
        object $buffer,
        int $instanceCount,
        int $firstInstance,
        string $packedMatrices,
        ?BatchBounds $bounds = null,
        ?string $staticKey = null,
    ): self {
        return new self(
            meshId: $meshId,
            materialId: $materialId,
            matrices: [],
            isStatic: false,
            instanceCount: $instanceCount,
            flatMatrices: [],
            packedMatrices: $packedMatrices,
            staticKey: $staticKey,
            bounds: $bounds,
            instanceBuffer: $buffer,
            firstInstance: $firstInstance,
        );
    }

    public function hasInstanceBuffer(): bool
    {
        return $this->instanceBuffer !== null;
    }

    public function hasFlatMatrices(): bool
    {
        return $this->flatMatrices !== [];
    }

    public function hasPackedMatrices(): bool
    {
        return $this->packedMatrices !== '';
    }

    public function hasStorageBuffer(): bool
    {
        return $this->storageBuffer !== null;
    }

    /** True when the instance count comes from a GPU-written argument buffer. */
    public function hasIndirectArgs(): bool
    {
        return $this->storageBuffer !== null && $this->indirectArgs !== null;
    }

    /**
     * Column-major instance floats regardless of flat/packed storage. In
     * flat mode returns the buffer directly; in packed mode unpacks the raw
     * f32 bytes once. Backends that cannot forward the packed bytes natively
     * (everything except vio) call this to reach their existing flat path.
     * Returns [] when neither buffer is populated (Mat4 mode). The flat buffer
     * is returned by reference (no copy) — this is the OpenGL instanced hot
     * path; only the packed branch allocates, which is fine (packed commands
     * only ever reach the non-vio backends in tests).
     *
     * @return float[]
     */
    public function flatMatricesResolved(): array
    {
        if ($this->packedMatrices !== '') {
            $unpacked = unpack('f*', $this->packedMatrices);
            if ($unpacked === false) {
                return [];
            }
            // 'f*' yields floats; the is_float guard keeps the type honest
            // without a cast (unpack's value type is mixed to the analyser).
            $out = [];
            foreach ($unpacked as $f) {
                if (is_float($f)) {
                    $out[] = $f;
                }
            }
            return $out;
        }
        return $this->flatMatrices;
    }

    /**
     * Effective instance count regardless of storage mode. Backends
     * should prefer this over count($matrices).
     */
    public function effectiveInstanceCount(): int
    {
        if ($this->instanceCount >= 0) {
            return $this->instanceCount;
        }
        return count($this->matrices);
    }
}
