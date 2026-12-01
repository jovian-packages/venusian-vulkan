#version 450

// The Vulkan CPU drawer's vertex shader: a point in frame pixels, whole numbers on pixel edges, placed on the frame.
// Its path's colour is passed on to the fragment shader as it is.

layout(location = 0) in vec2 point;
layout(location = 1) in vec4 rgba;  // the path's colour, 0..1, not multiplied by its alpha

layout(push_constant) uniform Draw {
    vec2 size;  // the frame's width and height in pixels
} draw;

layout(location = 0) flat out vec4 colour;

void main()
{
    gl_Position = vec4(point / draw.size * 2.0 - 1.0, 0.0, 1.0);
    colour = rgba;
}
