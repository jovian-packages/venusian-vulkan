#version 450
#extension GL_GOOGLE_include_directive : require

// A stroke's paint where its stencil let it through; a join's square is cut to its circle.

#include "common.glsl"

layout(location = 0) in vec2 local;
layout(location = 1) in vec3 disc;

layout(location = 0) out vec4 outColour;

void main()
{
    if (disc.z > 0.5 && dot(disc.xy, disc.xy) > 1.0) {
        discard;
    }
    outColour = shade(pc.colour, pc.paint.x, local);
}
