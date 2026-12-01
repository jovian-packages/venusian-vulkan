#version 450

// The Vulkan CPU drawer's fragment shader: every covered pixel takes the path's colour. Blending is the pipeline's.

layout(location = 0) flat in vec4 colour;

layout(location = 0) out vec4 color;

void main()
{
    color = colour;
}
