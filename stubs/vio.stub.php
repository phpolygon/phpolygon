<?php

/**
 * PHPStan stubs for ext-vio (php-vio).
 */

class VioContext {}
class VioShader {}
class VioPipeline {}
class VioMesh {}
class VioBuffer {}
class VioInstanceBuffer {}
class VioTexture {}
class VioFont {}
class VioFontFace {}
class VioSound {}
class VioRenderTarget {}
class VioCubemap {}
class VioComputePipeline {}

// ----------------------------------------------------------------
// Constants
// ----------------------------------------------------------------

const VIO_SHADER_AUTO     = -1;
const VIO_SHADER_SPIRV    = 1;
const VIO_SHADER_GLSL     = 2;
const VIO_SHADER_GLSL_RAW = 0;
const VIO_SHADER_MSL      = 3;
const VIO_CULL_BACK = 1;
const VIO_CULL_FRONT = 2;
const VIO_CULL_NONE = 0;
const VIO_BLEND_NONE = 0;
const VIO_BLEND_ALPHA = 1;
const VIO_BLEND_ADDITIVE = 2;
const VIO_BLEND_PREMULTIPLIED = 3;
const VIO_BLEND_MULTIPLY = 4;
const VIO_BLEND_SCREEN = 5;
const VIO_BLEND_MIN = 6;
const VIO_BLEND_MAX = 7;
const VIO_COLOR_R = 1;
const VIO_COLOR_G = 2;
const VIO_COLOR_B = 4;
const VIO_COLOR_A = 8;
const VIO_COLOR_RGB = 7;
const VIO_COLOR_RGBA = 15;

// Stencil state for vio_pipeline(['stencil' => [...]]) (php-vio >= 2.12)
const VIO_CMP_NEVER = 0;
const VIO_CMP_LESS = 1;
const VIO_CMP_EQUAL = 2;
const VIO_CMP_LEQUAL = 3;
const VIO_CMP_GREATER = 4;
const VIO_CMP_NOTEQUAL = 5;
const VIO_CMP_GEQUAL = 6;
const VIO_CMP_ALWAYS = 7;
const VIO_STENCIL_KEEP = 0;
const VIO_STENCIL_ZERO = 1;
const VIO_STENCIL_REPLACE = 2;
const VIO_STENCIL_INCR = 3;
const VIO_STENCIL_DECR = 4;
const VIO_STENCIL_INVERT = 5;
const VIO_STENCIL_INCR_WRAP = 6;
const VIO_STENCIL_DECR_WRAP = 7;
const VIO_DEPTH_LEQUAL = 1;
const VIO_DEPTH_LESS = 0;
const VIO_FLOAT2 = 2;
const VIO_FLOAT3 = 3;
const VIO_CURSOR_NORMAL = 0;
const VIO_CURSOR_DISABLED = 1;

const VIO_FILTER_NEAREST = 0;
const VIO_FILTER_LINEAR  = 1;
const VIO_WRAP_REPEAT = 0;
const VIO_WRAP_CLAMP  = 1;
const VIO_WRAP_MIRROR = 2;

// VIO_FEATURE_* — mirrors php-vio's vio_feature enum (include/vio_types.h).
const VIO_FEATURE_COMPUTE = 0;
const VIO_FEATURE_RAYTRACING = 1;
const VIO_FEATURE_TESSELLATION = 2;
const VIO_FEATURE_GEOMETRY = 3;
const VIO_FEATURE_MULTIVIEW = 4;
const VIO_FEATURE_3D_PIPELINE = 5;
const VIO_FEATURE_READ_PIXELS = 6;
const VIO_FEATURE_INSTANCED_DRAW = 7;
const VIO_FEATURE_RENDER_TARGET = 8;
const VIO_FEATURE_RENDER_TARGET_HDR = 9;
const VIO_FEATURE_RENDER_TARGET_DEPTH = 10;
const VIO_FEATURE_RENDER_TARGET_MSAA = 11;
const VIO_FEATURE_CUBEMAP = 12;
const VIO_FEATURE_DEPTH_BIAS = 13;
const VIO_FEATURE_SCISSOR = 14;
const VIO_FEATURE_TEXTURE_SWIZZLE = 15;
const VIO_FEATURE_NATIVE_2D_BATCH = 16;
const VIO_FEATURE_DEBUG_OUTPUT = 17;
const VIO_FEATURE_DSA = 18;
const VIO_FEATURE_BUFFER_STORAGE = 19;
const VIO_FEATURE_TEXTURE_STORAGE = 20;
const VIO_FEATURE_SEPARATE_SHADERS = 21;
const VIO_FEATURE_TEXTURE_3D = 22;
const VIO_FEATURE_RENDER_TARGET_CUBE = 23;
const VIO_FEATURE_MIPMAP_GEN = 24;
const VIO_FEATURE_MRT = 25;
const VIO_FEATURE_STORAGE_IMAGE = 26;
const VIO_FEATURE_VERTEX_STORAGE = 30;
// php-vio >= 2.12 (GAP-PHASE5)
const VIO_FEATURE_STENCIL = 31;
const VIO_FEATURE_GPU_TIMESTAMP = 32;
const VIO_FEATURE_FRAME_LATENCY = 33;
const VIO_FEATURE_HDR_OUTPUT = 34;
const VIO_FEATURE_INDIRECT_DRAW = 35;
const VIO_FEATURE_TEXTURE_ARRAY = 36;
const VIO_FEATURE_TEXTURE_COMPRESSION_BC = 37;
const VIO_FEATURE_SHADING_RATE = 38;
// vio_set_shading_rate() rates (php-vio >= 2.19)
const VIO_SHADING_RATE_1X1 = 0;
const VIO_SHADING_RATE_1X2 = 1;
const VIO_SHADING_RATE_2X1 = 2;
const VIO_SHADING_RATE_2X2 = 3;
const VIO_SHADING_RATE_4X4 = 4;
// php-vio >= 2.32 (temporal rendering, native upscalers); the engine probes them with
// defined() / constant() because older builds lack them
const VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE = 68;
const VIO_FEATURE_RENDER_TARGET_STORAGE = 69;
const VIO_FEATURE_UPSCALER_NATIVE = 70;
// php-vio >= 2.48 (native sRGB texture formats); probed with defined() / constant()
const VIO_FEATURE_TEXTURE_SRGB = 75;
// HLSL stage override (hull/domain shaders handed in as HLSL); probed with defined() / constant()
const VIO_FEATURE_HLSL_STAGE_OVERRIDE = 44;
const VIO_MAX_COLOR_ATTACHMENTS = 8;
const VIO_RT_DEPTH = -1; // vio_render_target_texture($rt, VIO_RT_DEPTH): depth of a colour target
const VIO_RT_ALL_LAYERS = -2; // vio_bind_render_target($ctx, $rt, VIO_RT_ALL_LAYERS): every layer of a layered target
const VIO_UPSCALER_FSR3 = 1;
const VIO_UPSCALER_DLSS = 2; // served by the vio_dlss plugin
const VIO_UPSCALER_XESS = 3; // reserved
const VIO_UPSCALE_NATIVE_AA = 0;
const VIO_UPSCALE_QUALITY = 1;
const VIO_UPSCALE_BALANCED = 2;
const VIO_UPSCALE_PERFORMANCE = 3;
const VIO_UPSCALE_ULTRA_PERFORMANCE = 4;

// Render-target colour attachment formats (vio_render_target 'attachments', vio_pipeline 'attachments')
const VIO_FORMAT_RGBA8      = 0;
const VIO_FORMAT_RGBA16F    = 1;
const VIO_FORMAT_RGBA32F    = 2;
const VIO_FORMAT_R11G11B10F = 3;
const VIO_FORMAT_RG16F      = 4;
const VIO_FORMAT_R16F       = 5;
const VIO_FORMAT_R32F       = 6;
const VIO_FORMAT_R8         = 7;
const VIO_FORMAT_RGB10A2    = 8; // HDR10 backbuffer / render target (php-vio >= 2.15)
// Block-compressed texture data for vio_texture(['format' => …]) / KTX2 (php-vio >= 2.18); not render-target formats
const VIO_FORMAT_BC1        = 9;
const VIO_FORMAT_BC3        = 10;
const VIO_FORMAT_BC4        = 11;
const VIO_FORMAT_BC5        = 12;
const VIO_FORMAT_BC7        = 13;

// ----------------------------------------------------------------
// Backend info
// ----------------------------------------------------------------

function vio_backend_name(VioContext $ctx): string {}

/** @return array<string, mixed>|false */
function vio_backend_info(VioContext $context): array|false {}

function vio_supports_feature(VioContext $ctx, int $feature): bool {}

/**
 * Adapters each backend can open, without a context; a backend name limits the scan.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function vio_adapters(?string $backend = null): array {}

/** @return array{name: string, vram_bytes: int, ram_bytes: int}|false */
function vio_gpu_info(): array|false {}

/** @return list<string> */
function vio_backends(): array {}

/**
 * Host thermal state. macOS / iOS read NSProcessInfo.thermalState
 * and return one of "nominal", "fair", "serious", "critical";
 * every other host returns "unknown". The string return type (not a
 * literal union) lets the caller's tryFrom() fallback stay defensive
 * in case future vio builds add new states.
 */
function vio_thermal_state(): string {}

// ----------------------------------------------------------------
// Cursor
// ----------------------------------------------------------------

function vio_set_cursor_mode(VioContext $ctx, int $mode): void {}

// ----------------------------------------------------------------
// Context lifecycle
// ----------------------------------------------------------------

/**
 * @param array<string, mixed> $config
 * @return VioContext|false
 */
function vio_create(string $backend, array $config): VioContext|false {}

function vio_destroy(VioContext $ctx): void {}

/**
 * @param array{present?: bool, window?: VioWindow|null} $options 'present' => false: a frame that only renders into
 *                                                                targets (VIO_FEATURE_EXPLICIT_PRESENT)
 */
function vio_begin(VioContext $ctx, array $options = []): void {}

function vio_end(VioContext $ctx): void {}

function vio_clear(VioContext $ctx, float $r, float $g, float $b, float $a): void {}

function vio_draw_2d(VioContext $ctx): void {}

function vio_draw_3d(VioContext $ctx): void {}

// ----------------------------------------------------------------
// Window
// ----------------------------------------------------------------

/** Returns the native window handle as an integer pointer (HWND on Windows,
 *  NSWindow* on macOS, X11 Window XID on Linux). Used by Vulkan / Metal / D3D
 *  surface creation paths that need the OS-level handle. */
function vio_native_window_handle(VioContext $ctx): int {}

/** @return array{int, int} */
function vio_window_size(VioContext $ctx): array {}

/** @return array{int, int} */
function vio_framebuffer_size(VioContext $ctx): array {}

/** @return array{float, float} */
function vio_content_scale(VioContext $ctx): array {}

function vio_pixel_ratio(VioContext $ctx): float {}

function vio_should_close(VioContext $ctx): bool {}

function vio_close(VioContext $ctx): void {}

function vio_poll_events(VioContext $ctx): void {}

function vio_set_title(VioContext $ctx, string $title): void {}

function vio_set_fullscreen(VioContext $ctx): void {}

function vio_set_borderless(VioContext $ctx): void {}

function vio_set_windowed(VioContext $ctx): void {}

function vio_set_window_size(VioContext $ctx, int $width, int $height): void {}

/**
 * php-vio >= 2.41: the window icon from RGBA images of several sizes (macOS:
 * the Dock icon; Wayland has none). [] restores the default.
 *
 * @param list<array{data: string, width: int, height: int}> $images
 */
function vio_set_window_icon(VioContext $ctx, array $images): bool {}

/**
 * php-vio >= 2.41: what the window platform can do ('name', 'window_icon', ...).
 *
 * @return array<string, string|bool>
 */
function vio_platform_info(): array {}

function vio_viewport(VioContext $ctx, int $x, int $y, int $width, int $height): void {}

// ----------------------------------------------------------------
// Input
// ----------------------------------------------------------------

/** @return array{float, float} */
function vio_mouse_position(VioContext $ctx): array {}

/** @return array{float, float} */
function vio_mouse_scroll(VioContext $ctx): array {}

function vio_mouse_button(VioContext $ctx, int $button): bool {}

function vio_key_pressed(VioContext $ctx, int $key): bool {}

/** @param callable(int, int, int): void $callback */
function vio_on_key(VioContext $ctx, callable $callback): void {}

/** @param callable(int): void $callback */
function vio_on_char(VioContext $ctx, callable $callback): void {}

/**
 * Called when the window gains (true) or loses (false) keyboard focus.
 *
 * @param callable(bool): void $callback
 */
function vio_on_focus(VioContext $ctx, callable $callback): void {}

/** On-screen-keyboard backspaces since the last call (iOS; 0 on desktop). */
function vio_ime_backspaces(VioContext $ctx): int {}

/** The clipboard as UTF-8 text ('' when empty); the system clipboard where the platform has one (php-vio >= 2.33). */
function vio_clipboard_get(): string {}

/** Write UTF-8 text to the clipboard (php-vio >= 2.33). */
function vio_clipboard_set(string $text): bool {}

/** The lower-case character a printable key types in the current layout, null when none / unknown (php-vio >= 2.33). */
function vio_key_name(int $key): ?string {}

/** Show the on-screen keyboard (iOS; no-op on desktop). */
function vio_keyboard_show(VioContext $ctx): void {}

/** Hide the on-screen keyboard (iOS; no-op on desktop). */
function vio_keyboard_hide(VioContext $ctx): void {}

/**
 * IDs of all connected gamepads/joysticks. Process-wide, like the other
 * vio_gamepad_* readers (no VioContext).
 *
 * @return int[]
 */
function vio_gamepads(): array {}

/** The name of a connected gamepad, null when none is connected under that id. */
function vio_gamepad_name(int $id): ?string {}

/**
 * Button states of a gamepad, indexed by VIO_GAMEPAD_* constants.
 *
 * @return array<int, bool>
 */
function vio_gamepad_buttons(int $id): array {}

// ----------------------------------------------------------------
// 3D: Shaders, pipelines, meshes
// ----------------------------------------------------------------

/**
 * @param array<string, mixed> $desc
 * @return VioShader|false
 */
function vio_shader(VioContext $ctx, array $desc): VioShader|false {}

/**
 * @param array<string, mixed> $desc
 * @return VioPipeline|false
 */
function vio_pipeline(VioContext $ctx, array $desc): VioPipeline|false {}

/**
 * 'vertices' is a float array or, from php-vio 2.48, a string of packed float32 interleaved per 'layout';
 * 'indices' an int array or such a string of uint16 / uint32 with 'index_type' naming the width (default
 * VIO_INDEX_UINT32). Older builds refuse strings with a warning and false.
 *
 * @param array<string, mixed> $desc
 * @return VioMesh|false
 */
function vio_mesh(VioContext $ctx, array $desc): VioMesh|false {}

function vio_bind_pipeline(VioContext $ctx, VioPipeline $pipeline): void {}

function vio_set_uniform(VioContext $ctx, string $name, int|float|array $value): void {}

function vio_draw(VioContext $ctx, VioMesh $mesh): void {}

/**
 * Draw a mesh multiple times using GPU instancing.
 * @param float[]|string $matrices Flat array of 4x4 model matrices (16 floats per instance) or packed binary string
 */
function vio_draw_instanced(VioContext $ctx, VioMesh $mesh, array|string $matrices, int $instanceCount): void {}

// ----------------------------------------------------------------
// Textures
// ----------------------------------------------------------------

/**
 * 'srgb' => true (php-vio >= 2.48, VIO_FEATURE_TEXTURE_SRGB): the colour channels of the file or data are
 * sRGB encoded - native sRGB format, the sampler returns linear values, alpha stays linear, generated mips
 * are filtered in linear space. RGBA8, BC1, BC3, BC7, ASTC; not with BC4 / BC5 or 'storage'.
 *
 * @param array<string, mixed> $desc
 * @return VioTexture|false
 */
function vio_texture(VioContext $ctx, array $desc): VioTexture|false {}

function vio_texture_3d(VioContext $ctx, array $desc): VioTexture|false {}

/** @return array{int, int} */
function vio_texture_size(VioTexture $tex): array {}
function vio_texture_update(VioContext $ctx, VioTexture $tex, string $data, int $x = 0, int $y = 0, int $width = 0, int $height = 0): bool {}

/**
 * Bind a texture to a sampler unit for 3D rendering.
 */
function vio_bind_texture(VioContext $ctx, VioTexture $texture, int $unit): void {}

// ----------------------------------------------------------------
// Cubemaps
// ----------------------------------------------------------------

/**
 * Load a cubemap from 6 face images or raw pixel data.
 *
 * File-based: $config = ['faces' => string[6]] (paths in +X,-X,+Y,-Y,+Z,-Z order)
 * Procedural: $config = ['pixels' => int[6][], 'width' => int, 'height' => int] (RGBA bytes per face)
 *
 * @param array<string, mixed> $config
 * @return VioCubemap|false
 */
function vio_cubemap(VioContext $ctx, array $config): VioCubemap|false {}

/**
 * Bind a cubemap to a sampler unit for 3D rendering.
 */
function vio_bind_cubemap(VioContext $ctx, VioCubemap $cubemap, int $unit): void {}

// ----------------------------------------------------------------
// Render targets (offscreen FBO)
// ----------------------------------------------------------------

/**
 * Keys: width, height, depth_only (bool), hdr, samples, cube, size, mipmaps, layers,
 * 'attachments' => VIO_FORMAT_*[] (MRT; php-vio >= 2.32: up to VIO_MAX_COLOR_ATTACHMENTS = 8,
 * before 4), 'storage' => bool (php-vio >= 2.32, VIO_FEATURE_RENDER_TARGET_STORAGE = 69, D3D12 /
 * Vulkan: the colour attachments double as compute storage images; the output of
 * vio_upscaler_dispatch()).
 *
 * @param array<string, mixed> $config
 * @return VioRenderTarget|false
 * @phpstan-impure
 */
function vio_render_target(VioContext $ctx, array $config): VioRenderTarget|false {}

function vio_bind_render_target(VioContext $ctx, VioRenderTarget $target, int $face = -1, int $level = 0): void {}
function vio_render_target_cubemap(VioRenderTarget $target): VioCubemap|false {}

/**
 * Top-down RGBA8 readback. php-vio >= 2.32: ['raw' => true] returns the attachment's texels
 * in its own format instead (bit-exact halves / floats / packed uint32; not for depth_only).
 *
 * @param array{raw?: bool}|null $options
 */
function vio_read_render_target(VioRenderTarget $target, int $face = -1, int $attachment = 0, ?array $options = null): string|false {}
function vio_generate_mipmaps(VioContext $ctx, VioRenderTarget|VioTexture|VioCubemap $object): bool {}

function vio_unbind_render_target(VioContext $ctx): void {}

/**
 * Get the depth or color texture from a render target for sampling ($attachment = MRT index).
 * php-vio >= 2.32: $attachment = VIO_RT_DEPTH selects the depth of a colour target
 * (VIO_FEATURE_RENDER_TARGET_DEPTH_SAMPLE = 68; single-sample 2D targets). VIO_RT_DEPTH (-1) and the
 * feature id are looked up with constant() - older builds lack them.
 */
function vio_render_target_texture(VioRenderTarget $target, int $attachment = 0): VioTexture {}

// ----------------------------------------------------------------
// 2D drawing
// ----------------------------------------------------------------

/** @param array<string, mixed> $options */
function vio_rect(VioContext $ctx, float $x, float $y, float $w, float $h, array $options = []): void {}

/** @param array<string, mixed> $options */
function vio_rounded_rect(VioContext $ctx, float $x, float $y, float $w, float $h, float $radius, array $options = []): void {}

/** @param array<string, mixed> $options */
function vio_circle(VioContext $ctx, float $cx, float $cy, float $r, array $options = []): void {}

/** @param array<string, mixed> $options */
function vio_line(VioContext $ctx, float $x1, float $y1, float $x2, float $y2, array $options = []): void {}

/** @param array<string, mixed> $options */
function vio_sprite(VioContext $ctx, VioTexture $tex, array $options = []): void {}

// ----------------------------------------------------------------
// 2D transforms and clipping
// ----------------------------------------------------------------

function vio_push_transform(VioContext $ctx, float $a, float $b, float $c, float $d, float $e, float $f): void {}

function vio_pop_transform(VioContext $ctx): void {}

function vio_push_scissor(VioContext $ctx, float $x, float $y, float $w, float $h): void {}

function vio_pop_scissor(VioContext $ctx): void {}

// ----------------------------------------------------------------
// Fonts and text
// ----------------------------------------------------------------

/**
 * Atlas rasterized at $size * $scale physical px; metrics reported in logical
 * $size units (devicePixelRatio). $scale clamped to >= 1.0. Options: 'sdf' => true|int
 * (signed-distance-field atlas, php-vio with the options parameter).
 *
 * @param array{sdf?: bool|int}|null $options
 * @return VioFont|false
 */
function vio_font(VioContext $ctx, string $path, float $size = 24.0, float $scale = 1.0, ?array $options = null): VioFont|false {}

/**
 * @return array{glyphs: int, rasterized: int, atlas_size: int, lazy: bool, sdf?: int}|false
 */
function vio_font_info(VioFont $font): array|false {}
function vio_font_face(string $path): VioFontFace|false {}
function vio_font_face_has_glyph(VioFontFace $face, int $codepoint): bool {}

/**
 * @param VioFontFace|list<VioFontFace> $faces
 * @param array{measure?: bool}|null $options
 * @return array{width: int, height: int, origin_x: int, baseline: int, advance: float, data?: string}|false
 */
function vio_text_bitmap(VioFontFace|array $faces, string $text, float $size, ?array $options = null): array|false {}

function vio_font_has_glyph(VioFont $font, int $codepoint): bool {}

/**
 * @param array<string, mixed> $options
 * @return array{width: float, height: float}
 */
function vio_text_measure(VioFont $font, string $text, array $options = []): array {}

/** @param array<string, mixed> $options */
function vio_text(VioContext $ctx, VioFont $font, string $text, float $x, float $y, array $options = []): void {}

// ----------------------------------------------------------------
// Audio
// ----------------------------------------------------------------

/** @return VioSound|false */
function vio_audio_load(string $path): VioSound|false {}

/**
 * @param array<string, mixed> $options Keys: volume (float), loop (bool), pan (float), pitch (float);
 *     since 2.36: spatial, relative (bool), position/velocity/direction (list{float, float, float}),
 *     doppler, min_distance, max_distance, rolloff, min_gain, max_gain (float), attenuation (string)
 */
function vio_audio_play(VioSound $sound, array $options = []): void {}

function vio_audio_stop(VioSound $sound): void {}

/** Pause without rewinding. */
function vio_audio_pause(VioSound $sound): void {}

/** Continue a paused sound. */
function vio_audio_resume(VioSound $sound): void {}

function vio_audio_volume(VioSound $sound, float $volume): void {}

function vio_audio_playing(VioSound $sound): bool {}

/** 3D position of a sound (miniaudio spatializer, absolute to the listener). */
function vio_audio_position(VioSound $sound, float $x, float $y, float $z): void {}

/** Listener position, facing direction and (since 2.36, all three or none) up vector. */
function vio_audio_listener(float $x, float $y, float $z, float $fx, float $fy, float $fz, ?float $ux = null, ?float $uy = null, ?float $uz = null): void {}

// --- since 2.36: live sound parameters, listener motion, offline engine ---

function vio_audio_pitch(VioSound $sound, float $pitch): void {}

function vio_audio_pan(VioSound $sound, float $pan): void {}

function vio_audio_spatial(VioSound $sound, bool $enabled, ?bool $relative = null): void {}

/** @param 'none'|'inverse'|'linear'|'exponential' $model */
function vio_audio_attenuation(VioSound $sound, string $model, ?float $min_distance = null, ?float $max_distance = null, ?float $rolloff = null, ?float $min_gain = null, ?float $max_gain = null): void {}

function vio_audio_velocity(VioSound $sound, float $x, float $y, float $z): void {}

function vio_audio_doppler(VioSound $sound, float $factor): void {}

function vio_audio_direction(VioSound $sound, float $x, float $y, float $z): void {}

/** Full cone angles in radians (0…2π, outer ≥ inner), outer gain 0…1. */
function vio_audio_cone(VioSound $sound, float $inner_angle, float $outer_angle, float $outer_gain): void {}

/** @return array<string, mixed> */
function vio_audio_state(VioSound $sound): array {}

function vio_audio_listener_velocity(float $x, float $y, float $z): void {}

function vio_audio_speed_of_sound(float $speed): void {}

/** @return array<string, mixed>|false */
function vio_audio_listener_state(): array|false {}

/** @param array<string, mixed> $options Keys: backends (list<string>), device (bool), sample_rate, channels (int) */
function vio_audio_init(array $options = []): bool {}

/** The playing backend, 'offline' for a device-less engine, false before the engine started. */
function vio_audio_backend(): string|false {}

/** @return list<string> */
function vio_audio_backends(): array {}

/** Interleaved 32-bit float PCM of the next $frames frames of an offline engine. */
function vio_audio_render(int $frames): string|false {}

/** Encoded bytes (any format vio_audio_load reads) → sound. */
function vio_audio_load_data(string $data): VioSound|false {}

/**
 * @return array{decode: list<string>, encode: list<string>, versions: array<string, string>}
 */
function vio_audio_formats(): array {}

/**
 * @param array<string, mixed> $options Keys: data (bool – $source holds bytes)
 * @return array{format: string, channels: int, sample_rate: int, input_sample_rate: int, frames: int, duration: float}|false
 */
function vio_audio_info(string $source, array $options = []): array|false {}

/**
 * @param array<string, mixed> $options Keys: data (bool), format ('s16'|'f32')
 * @return array{format: string, channels: int, sample_rate: int, input_sample_rate: int, frames: int, duration: float, pcm: string}|false
 */
function vio_audio_decode(string $source, array $options = []): array|false {}

/**
 * Interleaved signed 16-bit LE PCM → Ogg Opus / Ogg Vorbis bytes.
 * @param array<string, int|float|string|bool> $options
 */
function vio_audio_encode(string $pcm, int $sampleRate, int $channels, string $codec = 'opus', array $options = []): string|false {}

// ----------------------------------------------------------------
// Framebuffer readback
// ----------------------------------------------------------------

/**
 * Read all pixels from the current framebuffer as RGBA bytes.
 * @return string Raw RGBA pixel data (4 bytes per pixel)
 */
function vio_read_pixels(VioContext $ctx): string {}

// ----------------------------------------------------------------
// Async texture loading
// ----------------------------------------------------------------

/**
 * Decode an image file on a worker thread.
 *
 * @param array{srgb?: bool} $options php-vio >= 2.48: 'srgb' => true is carried into the poll result, which
 *                                    vio_texture() takes as is. Older builds have no second parameter.
 * @return resource|false
 */
function vio_texture_load_async(string $path, array $options = []): mixed {}

/**
 * @param resource $handle
 * @return array{width: int, height: int, data: string, srgb?: bool}|false|null null while still loading
 */
function vio_texture_load_poll(mixed $handle): array|false|null {}

// ----------------------------------------------------------------
// Async font loading
// ----------------------------------------------------------------

/**
 * Start loading a TTF/OTF font on a background worker thread. The glyph-atlas
 * rasterization runs off the render thread; the GPU upload is deferred to
 * vio_font_load_poll().
 *
 * @return resource|false Async load handle, or false on failure
 */
function vio_font_load_async(VioContext $ctx, string $path, float $size = 24.0, float $scale = 1.0): mixed {}

/**
 * Poll an async font load. Returns null while still loading, false on failure,
 * or a ready-to-use VioFont once the worker has finished (the atlas is uploaded
 * to the GPU inside this call, so it must run on the render thread).
 *
 * @param resource $handle Handle from vio_font_load_async()
 * @return VioFont|null|false
 */
function vio_font_load_poll($handle): VioFont|null|false {}

// ----------------------------------------------------------------
// GPU compute + batch uniforms (php-vio >= 2.1; feature-gated / fallback-guarded
// on the engine side, so older builds without these still work).
// ----------------------------------------------------------------

const VIO_COMPUTE_READ = 0;
const VIO_COMPUTE_WRITE = 1;

/** @param array<string,mixed> $config */
function vio_compute_pipeline(VioContext $context, array $config): VioComputePipeline|false {}

/** @param array<string,mixed> $config */
function vio_storage_buffer(VioContext $context, array $config): VioBuffer|false {}

function vio_compute_bind_buffer(VioContext $context, VioComputePipeline $pipeline, VioBuffer $buffer, int $slot, int $access): void {}

/** Bind a storage image (VioTexture created with 'storage' => true) — GLSL image2D/image3D at binding $slot. */
function vio_compute_bind_image(VioContext $context, VioComputePipeline $pipeline, VioTexture $texture, int $slot, int $access): void {}

function vio_compute_set_uniforms(VioContext $context, VioComputePipeline $pipeline, string $data): void {}

/** @param array<string,mixed>|null $options ['async' => bool] — record into the open frame instead of blocking */
function vio_compute_dispatch(VioContext $context, VioComputePipeline $pipeline, int $gx, int $gy, int $gz, ?array $options = null): void {}
function vio_compute_wait(VioContext $context): void {}

function vio_storage_buffer_read(VioContext $context, VioBuffer $buffer): string|false {}

/**
 * Bind a compute-written storage buffer to the GRAPHICS pipeline so the vertex
 * stage reads per-instance data via gl_InstanceIndex — no GPU->CPU readback.
 * Requires VIO_FEATURE_VERTEX_STORAGE; no-op otherwise. Call between
 * vio_bind_pipeline and vio_draw_instanced_from_buffer.
 */
function vio_bind_storage_buffer(VioContext $context, VioBuffer $buffer, int $binding, int $access): void {}

/**
 * Instanced draw whose per-instance data comes from a storage buffer bound via
 * vio_bind_storage_buffer, not a CPU buffer. Eliminates the readback that
 * vio_draw_instanced + vio_storage_buffer_read would need. Requires
 * VIO_FEATURE_VERTEX_STORAGE; no-op otherwise.
 */
function vio_draw_instanced_from_buffer(VioContext $context, VioMesh $mesh, int $instanceCount): void {}

/**
 * Batch form of vio_set_uniform — apply a map of ['u_name' => value, ...] in one
 * native call.
 *
 * @param array<string, int|float|array<float>> $uniforms
 */
function vio_set_uniforms(VioContext $context, array $uniforms): void {}

/** php-vio >= 2.13: index width of a mesh (2 = uint16, 4 = uint32, 0 = unindexed). */
function vio_mesh_index_bytes(VioMesh $mesh): int {}

/** Write $data into an existing buffer at $offset (no-op on OpenGL as of php-vio 2.24). */
function vio_update_buffer(VioBuffer $buffer, string $data, int $offset = 0): void {}

/**
 * php-vio >= 2.13 (VIO_FEATURE_GPU_TIMESTAMP): GPU time in ms of the most
 * recently completed frame, -1.0 when none is available yet / unsupported.
 */
function vio_gpu_frame_time(VioContext $context): float {}

/**
 * php-vio >= 2.31 (VIO_FEATURE_GPU_TIMESTAMP): named GPU mark inside the open
 * frame. It ends the section that began at the previous mark (or vio_begin).
 * Up to 32 per frame; false outside a frame, past the limit or without
 * timestamps. Names are 1 to 47 bytes (ValueError otherwise).
 */
function vio_gpu_timestamp(VioContext $context, string $name): bool {}

/**
 * php-vio >= 2.31 (VIO_FEATURE_GPU_TIMESTAMP): GPU ms of each named section of
 * the most recently completed frame, in mark order; a name used twice adds up.
 * [] until such a frame completed, false without timestamps.
 *
 * @return array<string, float>|false
 */
function vio_gpu_timings(VioContext $context): array|false {}

/**
 * php-vio >= 2.14: on-disk shader cache statistics for vio_create(['shader_cache' => dir]),
 * cumulative for the process.
 *
 * @return array{dir: ?string, hits: int, misses: int, stores: int}
 */
function vio_shader_cache_stats(): array {}

/**
 * php-vio >= 2.14: swapchain facts (buffer count, frame latency, waitable object,
 * HDR output, backbuffer format, shader model). Newer php-vio adds
 * shader_model_version and agility_sdk (>= 2.31) and hdr_composite (>= 2.37).
 *
 * @return array{buffer_count: int, frame_latency: int, waitable: bool, hdr_output: bool, format: int, shader_model: int, hdr_composite?: bool, shader_model_version?: int, agility_sdk?: int}
 */
function vio_swapchain_info(VioContext $context): array {}

/**
 * php-vio >= 2.17 (VIO_FEATURE_INDIRECT_DRAW): draw $mesh with arguments read
 * from a storage buffer created with vio_storage_buffer(['indirect' => true]) —
 * 5 uint32 {indexCount, instanceCount, firstIndex, baseVertex, firstInstance}
 * per indexed draw (4 for unindexed meshes); $maxDraws consecutive records from
 * byte $offset. Per-instance data comes from vio_bind_storage_buffer().
 */
function vio_draw_indirect(VioContext $context, VioMesh $mesh, VioBuffer $args, int $maxDraws = 1, int $offset = 0): void {}

/**
 * php-vio >= 2.18: texture from a KTX2 container in memory (2D / 2D array; R8, RGBA8,
 * BC1 / BC3 / BC4 / BC5 / BC7; no supercompression), stored mip chain uploaded as-is.
 *
 * sRGB containers load as UNORM unless 'srgb' => true (php-vio >= 2.48, VIO_FEATURE_TEXTURE_SRGB; a UNORM
 * container stays linear, an sRGB cubemap / 3D file is refused with it).
 *
 * @param array{mip_offset?: int, filter?: int, wrap?: int, anisotropy?: int, mipmaps?: bool, srgb?: bool}|null $options
 */
function vio_texture_ktx2(VioContext $context, string $bytes, ?array $options = null): VioTexture|false {}

/**
 * php-vio >= 2.19 (VIO_FEATURE_SHADING_RATE): variable rate shading for every following
 * draw, sticky until changed; false when the backend has no VRS or the rate is not offered.
 */
function vio_set_shading_rate(VioContext $context, int $rate): bool {}

/**
 * php-vio >= 2.32: native temporal upscalers (FSR 3.1, DLSS) on D3D12 / Vulkan.
 * Provider ids VIO_UPSCALER_FSR3 = 1, VIO_UPSCALER_DLSS = 2 (VIO_UPSCALER_XESS = 3 reserved);
 * quality modes VIO_UPSCALE_NATIVE_AA = 0 .. VIO_UPSCALE_ULTRA_PERFORMANCE = 4;
 * feature VIO_FEATURE_UPSCALER_NATIVE = 70 (looked up with constant(), older builds lack it).
 *
 * FSR 3.1 is built in and loads the FidelityFX runtime (`vio.ffx_path` / VIO_FFX_PATH).
 * DLSS is not part of php-vio: it comes from the plugin vio_dlss.dll (upscaler plugin ABI 1)
 * found via `vio.dlss_plugin_path` / VIO_DLSS_PLUGIN, else next to the PHP executable,
 * php_vio, PATH; the plugin loads NVIDIA's nvngx_dlss.dll (`vio.dlss_path` / VIO_DLSS_PATH)
 * and reads `vio.dlss_project_id` / `vio.dlss_engine_version`. Missing pieces: false, no warning.
 */
final class VioUpscaler {}

function vio_upscaler_supported(VioContext $context, int $provider = 1): bool {}

/**
 * Provider state: provider ('fsr3' | 'dlss'), backend, supported, reason, version, driver,
 * library, plugin (the plugin library the provider came from, '' when built in), device,
 * live, host_bytes; with a VioUpscaler also valid, quality, render_width, render_height,
 * display_width, display_height, preset ('' = provider default), jitter_phases, gpu_memory.
 *
 * @return array<string, mixed>
 */
function vio_upscaler_info(VioContext $context, VioUpscaler|int $which = 1, bool $probe = true): array {}

/** Starts a provider's first-use work on a worker thread and returns at once; info()['state'] follows it. */
function vio_upscaler_prepare(VioContext $context, int $provider): bool {}

/**
 * Options: display_width, display_height (required), provider, quality, render_width,
 * render_height, hdr, depth_inverted, depth_infinite, auto_exposure, dynamic_resolution,
 * jittered_motion, debug, 'preset' => one letter or null (DLSS model: 'j' | 'k' | 'l' | 'm',
 * CNN 'e' | 'f'; null = the provider's default per mode; FSR 3.1 has none: false + warning).
 *
 * @param array<string, mixed> $options
 */
function vio_upscaler_create(VioContext $context, array $options): VioUpscaler|false {}

/** @param array<string, mixed> $inputs */
function vio_upscaler_dispatch(VioContext $context, VioUpscaler $upscaler, array $inputs): bool {}

function vio_upscaler_destroy(VioUpscaler $upscaler): void {}

/** @return array{width: int, height: int}|false */
function vio_upscaler_render_size(VioContext $context, int $provider, int $quality, int $display_width, int $display_height): array|false {}

// Added for php-vio 2.43 (signatures from vio.stub.php, values from the extension).
final class VioAccelerationStructure {}
final class VioWindow {}
final class VioWorkGraph {}
function vio_bind_acceleration_structure(VioContext $context, VioAccelerationStructure $accelerationStructure, int $binding): void {}
function vio_texture_units(VioContext $context): array {}
function vio_acceleration_structure(VioContext $context, array $instances): VioAccelerationStructure|false {}
function vio_acceleration_structure_update(VioContext $context, VioAccelerationStructure $accelerationStructure, array $instances): string|false {}
function vio_bind_fragment_storage_buffer(VioContext $context, ?VioBuffer $buffer, int $binding): bool {}
function vio_set_shading_rate_image(VioContext $context, ?string $rates, int $tilesX = 0, int $tilesY = 0): bool {}
function vio_shading_rate_tile_size(VioContext $context): int {}
function vio_texture_release_index(VioContext $context, VioTexture|VioCubemap $texture): bool {}
function vio_texture_index(VioContext $context, VioTexture|VioCubemap $texture): int|false {}
function vio_draw_mesh_tasks(VioContext $context, int $x, int $y = 1, int $z = 1): void {}
function vio_work_graph(VioContext $context, array $desc): VioWorkGraph|false {}
function vio_work_graph_bind_buffer(VioContext $context, VioWorkGraph $graph, VioBuffer $buffer, int $slot): void {}
function vio_dispatch_graph(VioContext $context, VioWorkGraph $graph, string $records, int $count): void {}
const VIO_FEATURE_RAY_QUERY = 56;
const VIO_FEATURE_MESH_SHADER = 55;
const VIO_FEATURE_BINDLESS = 54;
const VIO_PATCHES = 6;
const VIO_FEATURE_RENDER_TARGET_LAYERED = 39;
const VIO_FEATURE_FRAGMENT_STORAGE = 27;
const VIO_FEATURE_SHADING_RATE_IMAGE = 53;
const VIO_FEATURE_DEPTH_MIPMAPS = 63;
const VIO_DEPTH_REDUCE_MAX = 0;
const VIO_FEATURE_WORK_GRAPHS = 58;

/** Persistent instance buffer (php-vio with vio_instance_buffer): packed mat4 instances that live on the GPU. */
function vio_instance_buffer(VioContext $context, string $data, int $capacity = 0): VioInstanceBuffer|false {}
function vio_instance_buffer_update(VioInstanceBuffer $buffer, string $data, int $offset = 0): bool {}
/** @return array{bytes: int, instances: int, native: bool} */
function vio_instance_buffer_info(VioInstanceBuffer $buffer): array {}
function vio_draw_instanced_buffer(VioContext $context, VioMesh $mesh, VioInstanceBuffer $buffer, int $instanceCount, int $firstInstance = 0): void {}
const VIO_INDEX_UINT16 = 2;
const VIO_INDEX_UINT32 = 4;

/**
 * Many draws in one crossing from packed records.
 *
 * @param list<array<string, mixed>> $draws
 */
function vio_submit_batch(VioContext $context, array $draws): void {}
