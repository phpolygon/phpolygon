#version 410 core

layout(location = 0) in vec3 a_position;
layout(location = 1) in vec3 a_normal;
layout(location = 2) in vec2 a_uv;
layout(location = 3) in vec4 a_instance_col0;
layout(location = 4) in vec4 a_instance_col1;
layout(location = 5) in vec4 a_instance_col2;
layout(location = 6) in vec4 a_instance_col3;

uniform mat4 u_model;
uniform mat4 u_view;
uniform mat4 u_projection;
uniform mat3 u_normal_matrix;
uniform int  u_use_instancing;

uniform float u_time;
#ifdef PHPOLYGON_INSTANCE_PARAMS
uniform vec2 u_instance_motion;   // x: seconds since the instances' sim tick, y: velocity range (m/s), see InstanceParams::packVelocity
#endif // PHPOLYGON_INSTANCE_PARAMS
uniform int   u_vertex_anim;
uniform float u_wave_amplitude;
uniform float u_wave_frequency;
uniform float u_wave_phase;

// Procedural cloth (mirrors mesh3d.vert.glsl). See Material::cloth()
// and Command\SetWind for the engine-side surface.
uniform int   u_cloth;
uniform float u_cloth_strength;
uniform float u_cloth_frequency;
uniform float u_cloth_phase;
uniform int   u_cloth_anchor_top;
uniform vec3  u_wind_direction;
uniform float u_wind_intensity;
uniform vec3  u_mesh_local_aabb_min;
uniform vec3  u_mesh_local_aabb_max;

// Foliage wind (Material::$foliageWind / $windFlutter, SetWind foliage fields).
// Kept identical in gbuffer.vert so SSAO sees the swayed surface.
uniform int   u_foliage_wind;
uniform float u_wind_flutter;
uniform int   u_foliage_tufts;    // Material::$windTufts: the mesh carries a phase per leaf tuft
uniform float u_foliage_motion;   // global scale: 1 normal, 0 still (reduced motion)
uniform vec2  u_foliage_fade;     // camera distance where the sway fades out (start, end)

// Grass blades (Material::$grass, SetGrass; mirrors every mesh vertex stage,
// GrassShaderConsistencyTest). uv.x = blade random, uv.y = 0 root .. 1 tip; the
// tuft hash rides in the instance matrix's unused m[0].w, read and cleared in main.
uniform int   u_grass;
uniform float u_grass_bend;       // tip displacement per unit wind, fraction of the blade height
uniform vec4  u_grass_range;      // full range, fade range, far height factor, push strength
uniform vec4  u_grass_push[4];    // benders: xyz position, w radius (0 = unused)
uniform vec4  u_grass_trail[16]; // footprints: x, z, floor(radius cm) + strength (0..0.99)

uniform mat4 u_light_space_matrix;
// Fur shells (shader plan 10.2, Material::$furLength): shell height 0..1, strand length (m), unused, on.
uniform vec4 u_fur;
// Decal depth offset (Material::$depthBias): clip-space z per w, negative = nearer. 0 for almost every material.
uniform float u_depth_bias;
// Spectral ocean (shader plan 10.2, Material::$oceanTexture): tile size (m), amplitude (m), loop (s), on.
uniform vec4  u_ocean;
uniform float u_ocean_chop;
#ifdef PHPOLYGON_OCEAN
uniform sampler3D u_ocean_tex;
vec3 oceanSample(vec2 xz, float time) {
    return textureLod(u_ocean_tex, vec3(xz / u_ocean.x, fract(time / u_ocean.z)), 0.0).rgb * 2.0 - 1.0;
}
// World-space displacement of a surface point and the normal of the displaced
// surface (from the height one texel to either side).
vec3 oceanDisplacement(vec3 wp, float time, out vec3 n) {
    vec3 s = oceanSample(wp.xz, time);
    float e = u_ocean.x / float(textureSize(u_ocean_tex, 0).x);
    float hx = oceanSample(wp.xz + vec2(e, 0.0), time).r - oceanSample(wp.xz - vec2(e, 0.0), time).r;
    float hz = oceanSample(wp.xz + vec2(0.0, e), time).r - oceanSample(wp.xz - vec2(0.0, e), time).r;
    float a = u_ocean.y;
    n = normalize(vec3(-hx * a / (2.0 * e), 1.0, -hz * a / (2.0 * e)));
    return vec3(s.g * u_ocean_chop, s.r, s.b * u_ocean_chop) * a;
}
#endif

out vec3 v_normal;
out vec3 v_worldPos;
out vec2 v_uv;
out vec4 v_lightSpacePos;
out vec3 v_localPos;
out vec3 v_localNormal;
out vec3 v_objectScale;
// The world position along the object's own axes, in metres (Material::$patternWorldScale).
out vec3 v_patternPos;

#ifdef PHPOLYGON_INSTANCE_PARAMS
// Three free floats for the fragment stage. A single draw takes them from u_draw_params,
// an instance from the unused m[0..2].w of its matrix (m[0].w is the tuft hash of grass).
uniform vec3 u_draw_params;
flat out vec3 v_instance_params;
flat out float v_instance_extra;
#endif // PHPOLYGON_INSTANCE_PARAMS

#ifdef PHPOLYGON_BINDLESS_MATERIALS
// Bindless materials (shader plan 10.1): the albedo's slot in the texture table - the
// draw's, or an instance's own from m[3].w = 2 + slot (cleared back to 1 before use).
uniform int u_albedo_slot;
flat out int v_albedo_slot;
#endif

#ifdef PHPOLYGON_MOTION
// Motion vectors (temporal AA / upscaling). Both clip positions are UNJITTERED:
// the surface point projected with this frame's and with last frame's camera,
// moved by last frame's model matrix (u_has_prev; non-instanced draws only) and
// animated at last frame's clock. The fragment stage turns them into a texture-
// space offset. Both go through the same expression, so a static surface under
// a still camera has exactly zero motion.
uniform mat4  u_curr_view_proj;
uniform mat4  u_prev_view_proj;
uniform mat4  u_prev_model;
uniform int   u_has_prev;
uniform float u_time_prev;
out vec4 v_currClip;
out vec4 v_prevClip;
#endif

// Grass tuft: thins out (the tuft hash against a density falling from full to
// fade range) and shrinks into the ground instead of popping, gets shorter
// toward the fade range, bends with the wind (gusts travel along the wind
// direction, the tip moves most) and away from benders, and keeps roughly its
// length (what bends sideways comes down).
vec3 grassBlade(vec3 pos, vec2 uv, mat4 model, float hash, float time) {
    vec3 origin = model[3].xyz;
    vec3 camPos = -(transpose(mat3(u_view)) * u_view[3].xyz);
    float fadeT = smoothstep(u_grass_range.x, u_grass_range.y, length(origin - camPos));
    float keep = clamp(((1.0 - fadeT) * 1.25 - hash) * 4.0, 0.0, 1.0);
    float k = keep * mix(1.0, u_grass_range.z, fadeT);
    if (k <= 0.0) {
        return vec3(pos.x, -0.05, pos.z);
    }
    pos.y = pos.y * k - (1.0 - keep) * 0.03;
    // Footprints (shader plan 6.1): where benders walked the blades stay pressed
    // down for a few seconds and rise again as the strength fades.
    float trodden = 0.0;
    for (int i = 0; i < 16; i++) {
        vec4 tr = u_grass_trail[i];
        if (tr.w <= 0.0) {
            continue;
        }
        float tRad = floor(tr.w) * 0.01;
        float tf = 1.0 - smoothstep(tRad * 0.25, tRad, length(origin.xz - tr.xy));
        trodden = max(trodden, tf * fract(tr.w));
    }
    pos.y *= 1.0 - 0.55 * trodden;
    float s2 = max(dot(model[0].xyz, model[0].xyz), 1e-8);
    float t = clamp(uv.y, 0.0, 1.0);
    float hw = max(pos.y, 0.0) * sqrt(s2);
    vec3 d = vec3(0.0);
    d.xz += vec2(cos(uv.x * 6.2831), sin(uv.x * 6.2831)) * (trodden * hw * t * 0.7);
    float amp = u_wind_intensity * u_foliage_motion;
    if (amp > 0.0) {
        vec3 wind = vec3(u_wind_direction.x, 0.0, u_wind_direction.z);
        wind = length(wind) > 1e-4 ? normalize(wind) : vec3(0.0, 0.0, 1.0);
        float along = dot(origin.xz, wind.xz);
        float across = dot(origin.xz, vec2(-wind.z, wind.x));
        float gust = 0.7 + 0.3 * sin(along * 0.35 - time * 1.9 + uv.x * 0.6)
                   + 0.15 * sin(along * 0.9 + across * 0.4 - time * 3.1);
        float flick = sin(time * 4.7 + uv.x * 23.0 + along * 1.3) * 0.12;
        d += wind * (u_grass_bend * amp * hw * t * (gust + flick));
    }
    for (int i = 0; i < 4; i++) {
        vec4 b = u_grass_push[i];
        if (b.w <= 0.0) {
            continue;
        }
        vec2 away = origin.xz - b.xz;
        float dist = length(away);
        float f = (1.0 - smoothstep(b.w * 0.3, b.w, dist)) * (1.0 - smoothstep(0.6, 2.5, abs(origin.y - b.y)));
        if (f <= 0.0) {
            continue;
        }
        vec2 dir = dist > 1e-3 ? away / dist : vec2(1.0, 0.0);
        d.xz += dir * (f * u_grass_range.w * hw * t);
    }
    float lat = length(d.xz);
    d.y -= min(lat * lat / max(2.0 * hw, 0.02), hw * 0.6);
    return pos + (transpose(mat3(model)) * d) / s2;
}

// Foliage sway of an object-space vertex. The bend grows with the square of
// the height above the plant's foot (0.09 m at 10 m per unit wind), so bark
// and foliage of one plant move together and a trunk foot never slides; leaf
// flutter adds motion toward the mesh's outer edge. The phase comes from the
// instance origin (model[3]), so neighbours never sway in lockstep, and the
// sway fades out with the camera distance.
vec3 foliageSway(vec3 pos, mat4 model, float time) {
    vec3 origin = model[3].xyz;
    vec3 camPos = -(transpose(mat3(u_view)) * u_view[3].xyz);
    float fade = 1.0 - smoothstep(u_foliage_fade.x, u_foliage_fade.y, length(origin - camPos));
    float amp = u_wind_intensity * u_foliage_motion * fade;
    if (amp <= 0.0) {
        return pos;
    }
    vec3 wind = vec3(u_wind_direction.x, 0.0, u_wind_direction.z);
    wind = length(wind) > 1e-4 ? normalize(wind) : vec3(0.0, 0.0, 1.0);
    float phase = dot(origin.xz, vec2(0.173, 0.291))
                + fract(sin(dot(origin.xz, vec2(12.9898, 78.233))) * 43758.5453) * 6.2831;
    float s2 = max(dot(model[0].xyz, model[0].xyz), 1e-8);
    float h = max(pos.y, 0.0) * sqrt(s2);
    float lean = 0.65 + 0.35 * sin(time * 0.9 + phase);
    float osc = sin(time * 1.7 + phase * 1.3) * 0.35 + sin(time * 2.9 + phase * 0.7) * 0.15;
    vec3 d = wind * (0.0009 * h * h * amp * (lean + osc));
    if (u_wind_flutter > 0.0) {
        vec3 c = (u_mesh_local_aabb_min + u_mesh_local_aabb_max) * 0.5;
        vec3 e = (u_mesh_local_aabb_max - u_mesh_local_aabb_min) * 0.5;
        float r = clamp(length(pos.xz - c.xz) / max(max(e.x, e.z), 1e-3), 0.0, 1.0);
        if (u_foliage_tufts == 1) {
            // Tuft mesh: uv.x = phase of the tuft, uv.y = 0 centre .. 1 leaf tip.
            r = 0.45 + 0.55 * clamp(a_uv.y, 0.0, 1.0);
            phase += a_uv.x * 6.2831;
        }
        vec3 f = vec3(sin(time * 4.1 + dot(pos, vec3(1.7, 0.9, 1.3)) + phase),
                      sin(time * 5.3 + dot(pos, vec3(0.8, 1.9, 1.1)) + phase) * 0.6,
                      cos(time * 3.7 + dot(pos, vec3(1.2, 0.6, 1.9)) + phase));
        d += f * (u_wind_flutter * r * amp);
    }
    // World offset back into object space (rotation + uniform scale).
    return pos + (transpose(mat3(model)) * d) / s2;
}

// Body wave (Material::$bodyWave, PHPolygon\Rendering\BodyWave): a wave runs
// along one local axis; the sideways offset grows from the anchor (s = 0) to the
// free end (s = 1) as s². Phase per object from its position. Kept identical in
// mesh3d.vert (vio + GL) and gbuffer.vert.
//   u_body_wave      = (amplitude, wavelength, speed, unused); amplitude 0 = off
//   u_body_wave_axis = (axis 0/1/2, anchor, extent, lateral 0/1/2 or 3 = circle)
uniform vec4 u_body_wave;
uniform vec4 u_body_wave_axis;

vec3 bodyWave(vec3 pos, mat4 model, float time) {
    float a = u_body_wave.x * u_foliage_motion;
    if (a == 0.0) {
        return pos;
    }
    int axis = int(u_body_wave_axis.x + 0.5);
    int lateral = int(u_body_wave_axis.w + 0.5);
    float along = axis == 0 ? pos.x : (axis == 1 ? pos.y : pos.z);
    float s = clamp((along - u_body_wave_axis.y) / u_body_wave_axis.z, 0.0, 1.0);
    float phase = fract(sin(dot(model[3].xyz, vec3(12.9898, 78.233, 37.719))) * 43758.5453) * 6.2831853;
    float arg = 6.2831853 * (s * abs(u_body_wave_axis.z) / max(u_body_wave.y, 1e-3) - time * u_body_wave.z) + phase;
    float d = a * s * s;
    if (lateral == 0) {
        pos.x += d * sin(arg);
    } else if (lateral == 1) {
        pos.y += d * sin(arg);
    } else if (lateral == 2) {
        pos.z += d * sin(arg);
    } else {
        pos.x += d * sin(arg);
        pos.z += d * 0.6 * cos(arg * 0.83);
    }
    return pos;
}

// Per-instance random numbers from the instance's origin: multiply, add, fract only, so
// every GPU draws the same (a sine hash depends on the driver's precision).
vec3 originHash(mat4 model) {
    vec3 p = fract(model[3].xyz * vec3(0.1031, 0.1030, 0.0973));
    p += dot(p, p.yxz + 33.33);
    return fract((p.xxy + p.yxx) * p.zyx);
}

// Breathing (Material::$breathing, shader plan 6.2): the vertices in a band of the
// object's height (the chest) swell along their normal and settle again, each instance
// in its own rhythm.
//   u_breath = (amplitude in metres, breaths per second, band bottom y, band top y)
uniform vec4 u_breath;

vec3 breathe(vec3 pos, mat4 model, float time) {
    if (u_breath.x <= 0.0 || u_breath.w <= u_breath.z) return pos;
    float h = (pos.y - u_breath.z) / (u_breath.w - u_breath.z);
    float band = smoothstep(0.0, 0.35, h) * (1.0 - smoothstep(0.65, 1.0, h));
    float phase = originHash(model).x * 6.2831853;
    float swell = 0.5 - 0.5 * cos(6.2831853 * time * u_breath.y + phase);
    float scale = max((length(model[0].xyz) + length(model[1].xyz) + length(model[2].xyz)) / 3.0, 1e-4);
    return pos + normalize(a_normal) * (u_breath.x * swell * band / scale);
}

// Instance colour variation (Material::$instanceTint, shader plan 6.2): each instance a
// little lighter or darker and a touch warmer or cooler, from its origin.
uniform float u_instance_tint;
flat out vec3 v_instance_tint;

vec3 instanceTint(mat4 model) {
    if (u_instance_tint <= 0.0) return vec3(1.0);
    vec3 h = originHash(model) - 0.5;
    float value = 1.0 + h.y * 0.35 * u_instance_tint;
    return value * vec3(1.0 + h.z * 0.14 * u_instance_tint, 1.0, 1.0 - h.z * 0.14 * u_instance_tint);
}

// Wave + cloth + foliage displacement of an object-space vertex at a given clock.
vec3 animatePosition(vec3 pos, mat4 model, float time, float grassHash) {
    pos = breathe(pos, model, time);
    pos = bodyWave(pos, model, time);
    if (u_vertex_anim == 1) {
        vec4 worldPosRaw = model * vec4(pos, 1.0);
        float t = time + u_wave_phase;
        float f = u_wave_frequency;
        float a = u_wave_amplitude;
        // Long rolling swell (dominant wave direction)
        float wave = sin(worldPosRaw.x * f * 0.15 + worldPosRaw.z * f * 0.08 + t * 0.7) * a * 0.6;
        // Secondary cross-swell
        wave += sin(worldPosRaw.x * f * 0.1 - worldPosRaw.z * f * 0.12 + t * 0.5 + 1.3) * a * 0.3;
        // Short choppy waves on top (smaller amplitude, higher frequency)
        wave += sin(worldPosRaw.x * f * 0.5 + worldPosRaw.z * f * 0.3 + t * 1.4) * a * 0.08;
        wave += sin(worldPosRaw.x * f * 0.7 - worldPosRaw.z * f * 0.6 + t * 1.8 + 2.7) * a * 0.04;
        pos.y += wave;
    }

    // Procedural cloth sway (mirrors mesh3d.vert.glsl)
    if (u_cloth == 1) {
        float aabbHeight = max(u_mesh_local_aabb_max.y - u_mesh_local_aabb_min.y, 1e-4);
        float yNorm = clamp((pos.y - u_mesh_local_aabb_min.y) / aabbHeight, 0.0, 1.0);
        float anchorWeight = u_cloth_anchor_top == 1 ? yNorm : (1.0 - yNorm);
        float swayMask = 1.0 - anchorWeight;
        float ct = time * u_cloth_frequency + u_cloth_phase;
        float cwave = sin(ct + pos.x * 2.0) * 0.7 + cos(ct * 1.3 + pos.z * 1.5) * 0.3;
        vec3 windDir = length(u_wind_direction) > 1e-4 ? normalize(u_wind_direction) : vec3(0.0, 0.0, 1.0);
        vec3 sway = windDir * (cwave * u_cloth_strength * u_wind_intensity * swayMask);
        sway.y *= 0.15;
        pos += sway;
    }

    if (u_grass == 1) {
        pos = grassBlade(pos, a_uv, model, grassHash, time);
    } else if (u_foliage_wind == 1) {
        pos = foliageSway(pos, model, time);
    }
    return pos;
}

// Vertex animation texture (shader plan 6.3, Material::$vatTexture): positions baked
// per frame (VatBaker: two RGBA8 texels per vertex, 16 bits per axis), played at
// fps and blended between neighbouring frames.
uniform vec4 u_vat;          // frames, fps, mode (1 = one clip, 2 = clip from the instance params), texels per vertex (3 = baked normals, else 2)
uniform vec3 u_vat_min;
uniform vec3 u_vat_extent;
// Instance params of this draw (x = first row of the clip, y = its frame count, z = time offset in
// seconds) for u_vat.z == 2: a crowd plays different clips, each instance at its own phase.
vec3 g_vat_ip = vec3(0.0);
#ifdef PHPOLYGON_VAT
#ifdef PHPOLYGON_VAT_FETCH
// Sampler-less: a separate texture read by texelFetch needs no sampler state, so it may sit above the
// backend's sampler limit (php-vio fetch_units). The binding is VioRenderer3D::VAT_SLOT.
layout(binding = 17) uniform texture2D u_vat_tex;
#else
uniform sampler2D u_vat_tex;
#endif
int vatStride() {
    return u_vat.w > 2.5 ? 3 : 2;
}
vec3 vatFrame(int f) {
    int s = vatStride();
    vec4 a = texelFetch(u_vat_tex, ivec2(gl_VertexID * s, f), 0) * 255.0;
    vec4 b = texelFetch(u_vat_tex, ivec2(gl_VertexID * s + 1, f), 0) * 255.0;
    vec3 q = vec3(a.r * 256.0 + a.g, a.b * 256.0 + a.a, b.r * 256.0 + b.g) / 65535.0;
    return u_vat_min + q * u_vat_extent;
}
// Octahedral normal of the third texel (VatBaker::bake(..., true)).
vec3 vatNormalFrame(int f) {
    vec4 n = texelFetch(u_vat_tex, ivec2(gl_VertexID * 3 + 2, f), 0) * 255.0;
    vec2 o = vec2(n.r * 256.0 + n.g, n.b * 256.0 + n.a) / 65535.0 * 2.0 - 1.0;
    vec3 v = vec3(o, 1.0 - abs(o.x) - abs(o.y));
    if (v.z < 0.0) {
        v.xy = (1.0 - abs(v.yx)) * vec2(v.x >= 0.0 ? 1.0 : -1.0, v.y >= 0.0 ? 1.0 : -1.0);
    }
    return normalize(v);
}
// The two frames to blend and the blend factor.
void vatPlay(out int f0, out int f1, out float t) {
    float frames = u_vat.x;
    float start = 0.0;
    float time = u_time;
    if (u_vat.z > 1.5) {
        frames = max(g_vat_ip.y, 1.0);
        start = g_vat_ip.x;
        time += g_vat_ip.z;
    }
    float fr = mod(time * u_vat.y, frames);
    int a = int(floor(fr));
    f0 = int(start) + a;
    f1 = int(start) + int(mod(float(a + 1), frames));
    t = fract(fr);
}
#endif
vec3 vatPosition(vec3 p) {
#ifdef PHPOLYGON_VAT
    if (u_vat.z > 0.5 && u_vat.x >= 1.0) {
        int f0;
        int f1;
        float t;
        vatPlay(f0, f1, t);
        return mix(vatFrame(f0), vatFrame(f1), t);
    }
#endif
    return p;
}
vec3 vatNormal(vec3 n) {
#ifdef PHPOLYGON_VAT
    if (u_vat.z > 0.5 && u_vat.x >= 1.0 && u_vat.w > 2.5) {
        int f0;
        int f1;
        float t;
        vatPlay(f0, f1, t);
        return normalize(mix(vatNormalFrame(f0), vatNormalFrame(f1), t));
    }
#endif
    return n;
}

void main() {
    mat4 model = u_model;
    if (u_use_instancing == 1) {
        model = mat4(a_instance_col0, a_instance_col1, a_instance_col2, a_instance_col3);
    }
    // Grass: the tuft hash rides in m[0].w (see grassBlade); clear it before use.
    float grassHash = 0.0;
    if (u_grass == 1) {
        grassHash = model[0].w;
        model[0].w = 0.0;
    }
#ifdef PHPOLYGON_INSTANCE_PARAMS
    vec3 instanceParams = u_draw_params;
    if (u_use_instancing == 1) {
        instanceParams = vec3(model[0].w, model[1].w, model[2].w);
        model[0].w = 0.0;
        model[1].w = 0.0;
        model[2].w = 0.0;
    }
    v_instance_params = instanceParams;
    // The 4th per-instance float rides in m[15] as -p4 (InstanceParams::withExtra); the matrix needs w = 1.
    float instanceExtra = 0.0;
    if (u_use_instancing == 1 && model[3].w < 0.5) {
        instanceExtra = -model[3].w;
        model[3].w = 1.0;
    }
    // Velocity in the 4th float (InstanceParams::packVelocity): move the instance on by the time since its sim tick.
    if (instanceExtra >= 1.0 && u_instance_motion.x > 0.0) {
        float pv = floor(instanceExtra + 0.25) - 1.0;
        vec2 vel = (vec2(floor(pv / 4096.0), mod(pv, 4096.0)) / 4095.0 * 2.0 - 1.0) * u_instance_motion.y;
        model[3].xz += vel * u_instance_motion.x;
    }
    v_instance_extra = instanceExtra;
    g_vat_ip = instanceParams;
#endif // PHPOLYGON_INSTANCE_PARAMS
#ifdef PHPOLYGON_BINDLESS_MATERIALS
    v_albedo_slot = u_albedo_slot;
    if (u_use_instancing == 1 && model[3].w > 1.5) {
        v_albedo_slot = int(model[3].w - 2.0 + 0.5);
    }
    model[3].w = 1.0;
#endif
    vec3 pos = animatePosition(vatPosition(a_position), model, u_time, grassHash);
    if (u_fur.w > 0.5 && u_fur.x > 0.0) {
        // Pushed out along the normal by the shell's share of the strand length, in
        // metres whatever the object's scale; the tips sag a little.
        float scale = max((length(model[0].xyz) + length(model[1].xyz) + length(model[2].xyz)) / 3.0, 1e-4);
        pos += normalize(a_normal) * (u_fur.x * u_fur.y / scale);
        pos.y -= u_fur.x * u_fur.x * u_fur.y * 0.3 / scale;
    }
    vec3 localNormal = vatNormal(a_normal);
#ifdef PHPOLYGON_OCEAN
    if (u_ocean.w > 0.5) {
        vec3 oceanN;
        mat3 m3 = mat3(model);
        pos += inverse(m3) * oceanDisplacement((model * vec4(pos, 1.0)).xyz, u_time, oceanN);
        localNormal = normalize(transpose(m3) * oceanN);
    }
#endif

    vec4 worldPos = model * vec4(pos, 1.0);
    v_worldPos = worldPos.xyz;
    v_localPos = pos;
    v_localNormal = localNormal;
    v_objectScale = vec3(length(model[0].xyz), length(model[1].xyz), length(model[2].xyz));
    vec3 axisLength = max(v_objectScale, vec3(1e-6));
    v_patternPos = vec3(dot(worldPos.xyz, model[0].xyz), dot(worldPos.xyz, model[1].xyz), dot(worldPos.xyz, model[2].xyz)) / axisLength;

    if (u_use_instancing == 1) {
        // Per-instance model: always compute normal matrix from instance transform
        v_normal = mat3(transpose(inverse(model))) * localNormal;
    } else {
        // Per-object: use precomputed normal matrix, fall back to model if zero
        bool isZero = (u_normal_matrix[0] == vec3(0.0) &&
                       u_normal_matrix[1] == vec3(0.0) &&
                       u_normal_matrix[2] == vec3(0.0));
        if (isZero) {
            v_normal = mat3(transpose(inverse(model))) * localNormal;
        } else {
            v_normal = u_normal_matrix * localNormal;
        }
    }

    v_uv = a_uv;
    v_instance_tint = instanceTint(model);
    v_lightSpacePos = u_light_space_matrix * worldPos;
    gl_Position = u_projection * u_view * worldPos;
    gl_Position.z += u_depth_bias * gl_Position.w;

#ifdef PHPOLYGON_MOTION
    mat4 prevModel = (u_has_prev == 1 && u_use_instancing == 0) ? u_prev_model : model;
    if (u_grass == 1) {
        prevModel[0].w = 0.0;
    }
    vec3 prevPos = animatePosition(a_position, prevModel, u_time_prev, grassHash);
#ifdef PHPOLYGON_OCEAN
    if (u_ocean.w > 0.5) {
        vec3 prevN;
        prevPos += inverse(mat3(prevModel)) * oceanDisplacement((prevModel * vec4(prevPos, 1.0)).xyz, u_time_prev, prevN);
    }
#endif
    v_currClip = u_curr_view_proj * (model * vec4(pos, 1.0));
    v_prevClip = u_prev_view_proj * (prevModel * vec4(prevPos, 1.0));
#endif
}
