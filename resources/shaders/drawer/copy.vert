#version 450

// The Vulkan CPU drawer's own, for multisampling: one triangle that covers the whole frame. The scissor and the render
// area keep it to the clip.

void main()
{
    vec2 corner = vec2((gl_VertexIndex << 1) & 2, gl_VertexIndex & 2);
    gl_Position = vec4(corner * 2.0 - 1.0, 0.0, 1.0);
}
