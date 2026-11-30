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
uniform int  u_use_instancing;

// PHPOLYGON_SHADOW_MULTIVIEW (VioRenderer3D multiview shadow pass): one draw renders every sun cascade,
// view v into layer v of a layered depth target, each with its own light matrix.
#ifdef PHPOLYGON_SHADOW_MULTIVIEW
uniform mat4 u_view_proj_0;
uniform mat4 u_view_proj_1;
uniform mat4 u_view_proj_2;
#endif

out vec3 v_shadow_world;   // world position, for the dappled-shadow gaps (shadow.frag)
#ifdef PHPOLYGON_SHADOW_CUTOUT
out vec2 v_shadow_uv;      // for the cut-out test (shadow.frag)
#endif

// Foliage sway in the shadow (shader plan 6.1): the same trunk-and-crown bend as
// mesh3d.vert's foliageSway (without leaf flutter), so a tree's shadow moves with
// the tree. The fade uses the player camera, not the light view.
uniform int   u_foliage_wind;
uniform float u_time;
#ifdef PHPOLYGON_INSTANCE_PARAMS
uniform vec2 u_instance_motion;   // x: seconds since the instances' sim tick, y: velocity range (m/s), see InstanceParams::packVelocity
#endif // PHPOLYGON_INSTANCE_PARAMS
uniform vec3  u_wind_direction;
uniform float u_wind_intensity;
uniform float u_foliage_motion;
uniform vec2  u_foliage_fade;
uniform vec3  u_shadow_camera_pos;

// Baked vertex animation (Material::$vatTexture) in the shadow, PHPOLYGON_VAT programs only: the same
// frame fetch as mesh3d.vert (two RGBA8 texels per vertex, 16 bits per axis, played at fps and blended
// between neighbouring frames), so a baked crowd casts the shadow of the pose it is drawn in.
#ifdef PHPOLYGON_VAT
uniform vec4 u_vat;          // frames, fps, mode (1 = one clip, 2 = clip from the instance params), texels per vertex
uniform vec3 u_vat_min;
uniform vec3 u_vat_extent;
uniform vec3 u_draw_params;  // instance params of a draw that is not instanced
#ifdef PHPOLYGON_VAT_FETCH
layout(binding = 17) uniform texture2D u_vat_tex;
#else
uniform sampler2D u_vat_tex;
#endif
vec3 g_vat_ip = vec3(0.0);
vec3 vatFrame(int f) {
    int s = u_vat.w > 2.5 ? 3 : 2;
    vec4 a = texelFetch(u_vat_tex, ivec2(gl_VertexID * s, f), 0) * 255.0;
    vec4 b = texelFetch(u_vat_tex, ivec2(gl_VertexID * s + 1, f), 0) * 255.0;
    vec3 q = vec3(a.r * 256.0 + a.g, a.b * 256.0 + a.a, b.r * 256.0 + b.g) / 65535.0;
    return u_vat_min + q * u_vat_extent;
}
vec3 vatPosition(vec3 p) {
    if (u_vat.z > 0.5 && u_vat.x >= 1.0) {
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
        int f0 = int(start) + a;
        int f1 = int(start) + int(mod(float(a + 1), frames));
        return mix(vatFrame(f0), vatFrame(f1), fract(fr));
    }
    return p;
}
#endif // PHPOLYGON_VAT

vec3 foliageSway(vec3 pos, mat4 model) {
    vec3 origin = model[3].xyz;
    float fade = 1.0 - smoothstep(u_foliage_fade.x, u_foliage_fade.y, length(origin - u_shadow_camera_pos));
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
    float lean = 0.65 + 0.35 * sin(u_time * 0.9 + phase);
    float osc = sin(u_time * 1.7 + phase * 1.3) * 0.35 + sin(u_time * 2.9 + phase * 0.7) * 0.15;
    vec3 d = wind * (0.0009 * h * h * amp * (lean + osc));
    return pos + (transpose(mat3(model)) * d) / s2;
}

void main() {
    mat4 model = u_model;
    if (u_use_instancing == 1) {
        model = mat4(a_instance_col0, a_instance_col1, a_instance_col2, a_instance_col3);
    }
#ifdef PHPOLYGON_VAT
    vec3 vatParams = u_draw_params;
    if (u_use_instancing == 1) {
        vatParams = vec3(model[0].w, model[1].w, model[2].w);
    }
    g_vat_ip = vatParams;
#endif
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
    vec3 pos = a_position;
#ifdef PHPOLYGON_VAT
    pos = vatPosition(pos);
#endif
    if (u_foliage_wind == 1) {
        pos = foliageSway(pos, model);
    }
    vec4 world = model * vec4(pos, 1.0);
    v_shadow_world = world.xyz;
#ifdef PHPOLYGON_SHADOW_CUTOUT
    v_shadow_uv = a_uv;
#endif
#ifdef PHPOLYGON_SHADOW_MULTIVIEW
    gl_Position = (gl_ViewIndex == 0 ? u_view_proj_0 : (gl_ViewIndex == 1 ? u_view_proj_1 : u_view_proj_2)) * world;
#else
    gl_Position = u_projection * u_view * world;
#endif
}
