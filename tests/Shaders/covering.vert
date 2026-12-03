// One triangle over the whole target, with the texture coordinate (0, 0) at the first texel of the first row.
#version 450

layout(location = 0) out vec2 uv;

void main() {
    vec2 corner = vec2(gl_VertexIndex == 1 ? 3.0 : -1.0, gl_VertexIndex == 2 ? 3.0 : -1.0);
    gl_Position = vec4(corner, 0.0, 1.0);
    uv = vec2(corner.x * 0.5 + 0.5, 0.5 - corner.y * 0.5);
}
