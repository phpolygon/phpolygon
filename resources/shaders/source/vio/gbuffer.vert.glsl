#version 410 core

// SSAO G-buffer vertex stage.
//
// Mirrors the geometry transform of mesh3d.vert.glsl (instancing + the same
// procedural water/cloth vertex animation) so the G-buffer's depth and normal
// line up EXACTLY with what the forward opaque pass rasterises — any mismatch
// (e.g. skipping the water wave) would make AO sample stale positions and
// produce haloing at animated surfaces. We only emit what the SSAO frag needs:
// the VIEW-space normal and the VIEW-space position (for linear depth).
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

// Vertex-animation uniforms (kept byte-for-byte identical to mesh3d.vert so
// animated water/cloth surfaces write the SAME deformed position here).
uniform float u_time;
#ifdef PHPOLYGON_INSTANCE_PARAMS
uniform vec2 u_instance_motion;   // x: seconds since the instances' sim tick, y: velocity range (m/s), see InstanceParams::packVelocity
#endif // PHPOLYGON_INSTANCE_PARAMS
uniform int   u_vertex_anim;
uniform float u_wave_amplitude;
uniform float u_wave_frequency;
uniform float u_wave_phase;

uniform int   u_cloth;
uniform float u_cloth_strength;
uniform float u_cloth_frequency;
uniform float u_cloth_phase;
uniform int   u_cloth_anchor_top;
uniform vec3  u_wind_direction;
uniform float u_wind_intensity;
uniform vec3  u_mesh_local_aabb_min;
uniform vec3  u_mesh_local_aabb_max;

// Foliage wind — identical math to mesh3d.vert.glsl (foliageSway).
uniform int   u_foliage_wind;
uniform float u_wind_flutter;
uniform int   u_foliage_tufts;    // Material::$windTufts: the mesh carries a phase per leaf tuft
uniform float u_foliage_motion;
uniform vec2  u_foliage_fade;

// Grass blades (Material::$grass, SetGrass; mirrors every mesh vertex stage,
// GrassShaderConsistencyTest). uv.x = blade random, uv.y = 0 root .. 1 tip; the
// tuft hash rides in the instance matrix's unused m[0].w, read and cleared in main.
uniform int   u_grass;
uniform float u_grass_bend;       // tip displacement per unit wind, fraction of the blade height
uniform vec4  u_grass_range;      // full range, fade range, far height factor, push strength
uniform vec4  u_grass_push[4];    // benders: xyz position, w radius (0 = unused)
uniform vec4  u_grass_trail[16]; // footprints: x, z, floor(radius cm) + strength (0..0.99)

out vec3 v_viewNormal; // surface normal in view space
out vec3 v_viewPos;    // fragment position in view space
out vec2 v_worldXZ;    // world-space XZ (for the ocean shoreline reflectivity fade)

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

void main() {
    mat4 model = u_model;
    if (u_use_instancing == 1) {
        model = mat4(a_instance_col0, a_instance_col1, a_instance_col2, a_instance_col3);
    }
#ifdef PHPOLYGON_INSTANCE_PARAMS
    model[0].w = 0.0;
    model[1].w = 0.0;
    model[2].w = 0.0;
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
#endif // PHPOLYGON_INSTANCE_PARAMS
    // Grass: the tuft hash rides in m[0].w (see grassBlade); clear it before use.
    float grassHash = 0.0;
    if (u_grass == 1) {
        grassHash = model[0].w;
        model[0].w = 0.0;
    }
    vec3 pos = bodyWave(a_position, model, u_time);

    // Water swell — identical math to mesh3d.vert.glsl.
    if (u_vertex_anim == 1) {
        vec4 worldPosRaw = model * vec4(pos, 1.0);
        float t = u_time + u_wave_phase;
        float f = u_wave_frequency;
        float a = u_wave_amplitude;
        float wave = sin(worldPosRaw.x * f * 0.15 + worldPosRaw.z * f * 0.08 + t * 0.7) * a * 0.6;
        wave += sin(worldPosRaw.x * f * 0.1 - worldPosRaw.z * f * 0.12 + t * 0.5 + 1.3) * a * 0.3;
        wave += sin(worldPosRaw.x * f * 0.5 + worldPosRaw.z * f * 0.3 + t * 1.4) * a * 0.08;
        wave += sin(worldPosRaw.x * f * 0.7 - worldPosRaw.z * f * 0.6 + t * 1.8 + 2.7) * a * 0.04;
        pos.y += wave;
    }

    // Procedural cloth sway — identical math to mesh3d.vert.glsl.
    if (u_cloth == 1) {
        float aabbHeight = max(u_mesh_local_aabb_max.y - u_mesh_local_aabb_min.y, 1e-4);
        float yNorm = clamp((pos.y - u_mesh_local_aabb_min.y) / aabbHeight, 0.0, 1.0);
        float anchorWeight = u_cloth_anchor_top == 1 ? yNorm : (1.0 - yNorm);
        float swayMask = 1.0 - anchorWeight;
        float ct = u_time * u_cloth_frequency + u_cloth_phase;
        float cwave = sin(ct + pos.x * 2.0) * 0.7 + cos(ct * 1.3 + pos.z * 1.5) * 0.3;
        vec3 windDir = length(u_wind_direction) > 1e-4 ? normalize(u_wind_direction) : vec3(0.0, 0.0, 1.0);
        vec3 sway = windDir * (cwave * u_cloth_strength * u_wind_intensity * swayMask);
        sway.y *= 0.15;
        pos += sway;
    }

    if (u_grass == 1) {
        pos = grassBlade(pos, a_uv, model, grassHash, u_time);
    } else if (u_foliage_wind == 1) {
        pos = foliageSway(pos, model, u_time);
    }

    vec4 worldPos = model * vec4(pos, 1.0);
    vec4 viewPos  = u_view * worldPos;
    v_viewPos = viewPos.xyz;
    v_worldXZ = worldPos.xz;

    // World normal, then rotate into view space. We rebuild the world normal the
    // same way mesh3d.vert does (per-instance vs precomputed matrix) so flat /
    // instanced geometry agree, then apply the view rotation (mat3 of u_view).
    vec3 worldNormal;
    if (u_use_instancing == 1) {
        worldNormal = mat3(transpose(inverse(model))) * a_normal;
    } else {
        bool isZero = (u_normal_matrix[0] == vec3(0.0) &&
                       u_normal_matrix[1] == vec3(0.0) &&
                       u_normal_matrix[2] == vec3(0.0));
        worldNormal = isZero ? (mat3(transpose(inverse(model))) * a_normal)
                             : (u_normal_matrix * a_normal);
    }
    v_viewNormal = mat3(u_view) * worldNormal;

    gl_Position = u_projection * viewPos;
}
