#version 450

// The Vulkan CPU drawer's own, for multisampling: the frame's pixel, written to every sample of the multisample image
// as it is, so what the paths blend over is what the frame holds.

layout(input_attachment_index = 0, set = 0, binding = 0) uniform subpassInput frame;

layout(location = 0) out vec4 color;

void main()
{
    color = subpassLoad(frame);
}
