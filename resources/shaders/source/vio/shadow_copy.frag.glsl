#version 410 core

// Copies a cached static shadow map into a cascade's depth target (php-vio has no depth
// copy): the pass runs over a target cleared to 1.0 with depth test LEQUAL, so writing
// the cached depth leaves an empty texel (1.0) as it is. The dynamic casters are drawn on
// top afterwards and win where they are nearer.
uniform sampler2D u_src;

out vec4 frag_color;

void main() {
    float d = texelFetch(u_src, ivec2(gl_FragCoord.xy), 0).r;
    gl_FragDepth = d;
    frag_color = vec4(d, d, d, 1.0);
}
