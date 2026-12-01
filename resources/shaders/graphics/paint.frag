#version 450
#extension GL_GOOGLE_include_directive : require

// A path's paint where its stencil let it through. Its edge is the multisampled stencil's.

#include "common.glsl"

layout(location = 0) in vec2 local;

layout(location = 0) out vec4 outColour;

void main()
{
    outColour = shade(pc.colour, pc.paint.x, local);
}
