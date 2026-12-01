#version 450

// Along each of the rect's axes, how far the pixel's centre is inside in pixels, plus a half, clamped; the two
// multiplied.

layout(location = 0) in vec2 local;
layout(location = 1) flat in vec4 box;
layout(location = 2) flat in vec2 pixel;
layout(location = 3) flat in vec4 colour;

layout(location = 0) out vec4 outColour;

void main()
{
    vec2 inside = clamp((box.zw - abs(local - box.xy)) / pixel + 0.5, 0.0, 1.0);
    outColour = colour * (inside.x * inside.y);
}
