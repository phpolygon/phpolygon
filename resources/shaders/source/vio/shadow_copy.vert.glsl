#version 410 core

layout(location = 0) in vec3 a_position;
layout(location = 1) in vec2 a_uv;

// Fullscreen quad of the static-shadow copy pass: every fragment of the cascade
// target reads the texel at its own position from the cached map (shadow_copy.frag).
void main() {
    gl_Position = vec4(a_position.xy, 0.0, 1.0);
}
