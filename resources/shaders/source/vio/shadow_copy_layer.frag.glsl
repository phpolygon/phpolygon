#version 410 core

// Copies one layer of the multiview shadow pass's layered depth target into a cascade's
// own depth target (the mesh shaders sample three separate cascade maps): same technique
// as shadow_copy.frag, reading a texture array instead of a plain texture.
uniform sampler2DArray u_src;
uniform int u_layer;

out vec4 frag_color;

void main() {
    float d = texelFetch(u_src, ivec3(ivec2(gl_FragCoord.xy), u_layer), 0).r;
    gl_FragDepth = d;
    frag_color = vec4(d, d, d, 1.0);
}
