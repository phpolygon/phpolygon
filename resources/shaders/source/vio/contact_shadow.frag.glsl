#version 410 core

// Screen-space contact shadows (shader plan 3.3): a short march from each pixel
// toward the sun through the G-buffer depth catches the small occluders the
// shadow map is too coarse for (a cup on a table, a foot on the floor, the gap
// under a bench). Runs at the G-buffer's size before the MRT composite, which
// averages the result over 3x3 pixels and scales the sun term with it.
//
// Output: r = factor on the sun term, a = linear view depth (0 = no geometry).
//
// Two rules keep the march from darkening pixels nothing occludes:
// - Depth is read from single texels. A filtered read at a silhouette returns a
//   depth between the two surfaces (or between a surface and the sky's 0), a
//   surface that does not exist and that a ray passing behind the silhouette hits.
// - A texel counts as an occluder only if it lies above the tangent plane of the
//   receiving pixel. A single texel's depth is that of its centre, not of the
//   point the ray is over, so under a low sun a flat floor would shadow itself.

in vec2 v_uv;

uniform sampler2D u_gbuffer;     // rg view normal (octahedral), b reflectivity, a linear view depth
uniform vec4  u_contact;         // xyz: direction to the sun in view space, w: strength
uniform vec4  u_contact_ray;     // x: ray length in m, y: thickness in m
uniform float u_proj00;
uniform float u_proj11;
uniform float u_uv_flip_y;

out vec4 frag_color;

// Offsets of the march start, one per pixel of a 3x3 tile: whether a ray meets a thin
// occluder depends on where its samples fall, and any 3x3 window of the tile holds
// all nine offsets, which the composite's average turns into a coverage.
const int MARCH_TILE[9] = int[](
    0, 5, 7,
    6, 1, 3,
    4, 8, 2
);

// View normal from the G-buffer's octahedral pair (inverse of gbuffer.frag's octEncode).
vec3 decodeViewNormal(vec2 e) {
    vec3 n = vec3(e, 1.0 - abs(e.x) - abs(e.y));
    float t = max(-n.z, 0.0);
    n.x += n.x >= 0.0 ? -t : t;
    n.y += n.y >= 0.0 ? -t : t;
    return normalize(n);
}

vec3 contactViewPos(vec2 uv, float d) {
    vec2 ndc = uv * 2.0 - 1.0;
    ndc.y *= u_uv_flip_y;
    return vec3(ndc.x * d / u_proj00, ndc.y * d / u_proj11, -d);
}

vec2 contactUV(vec3 p) {
    vec2 ndc = vec2(p.x * u_proj00, p.y * u_proj11) / max(-p.z, 1e-4);
    ndc.y *= u_uv_flip_y;
    return ndc * 0.5 + 0.5;
}

float contactShadow(ivec2 pixel, ivec2 size, vec4 g) {
    float depth = g.a;
    if (depth > 60.0) {
        return 1.0; // too far for a few centimetres to matter
    }
    vec3 L = u_contact.xyz;
    vec3 receiver = contactViewPos((vec2(pixel) + 0.5) / vec2(size), depth);
    vec3 N = decodeViewNormal(g.rg);
    if (dot(N, L) < 0.0) {
        N = -N; // the side of the surface the sun is on (two-sided surfaces)
    }
    // Height over the receiver's plane an occluder needs; covers the FP16 depth steps.
    float above = 0.005 + depth * 0.001;
    // Start a little toward the sun so the surface does not shadow itself.
    vec3 P = contactViewPos(v_uv, depth) + L * (0.02 + depth * 0.002);
    ivec2 tile = ivec2(gl_FragCoord.xy) % 3;
    float jitter = (float(MARCH_TILE[tile.y * 3 + tile.x]) + 0.5) / 9.0;
    const int STEPS = 12;
    float thick = u_contact_ray.y * (1.0 + depth * 0.02);
    for (int i = 1; i <= STEPS; i++) {
        float f = (float(i) - jitter) / float(STEPS);
        vec3 S = P + L * (u_contact_ray.x * f);
        vec2 suv = contactUV(S);
        if (suv.x < 0.0 || suv.x > 1.0 || suv.y < 0.0 || suv.y > 1.0 || S.z >= 0.0) {
            break;
        }
        ivec2 texel = min(ivec2(suv * vec2(size)), size - 1);
        float sd = texelFetch(u_gbuffer, texel, 0).a;
        float delta = -S.z - sd;
        if (sd > 0.0 && delta > 0.0 && delta < thick
            && dot(contactViewPos((vec2(texel) + 0.5) / vec2(size), sd) - receiver, N) > above) {
            // Fade with distance along the ray so the contact edge stays soft.
            return 1.0 - u_contact.w * (1.0 - f * 0.6);
        }
    }
    return 1.0;
}

void main() {
    ivec2 size = textureSize(u_gbuffer, 0);
    ivec2 pixel = clamp(ivec2(v_uv * vec2(size)), ivec2(0), size - 1);
    vec4 g = texelFetch(u_gbuffer, pixel, 0);
    if (g.a <= 0.0) {
        frag_color = vec4(1.0, 0.0, 0.0, 0.0); // sky
        return;
    }
    frag_color = vec4(contactShadow(pixel, size, g), 0.0, 0.0, g.a);
}
