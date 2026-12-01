#version 450
#extension GL_GOOGLE_include_directive : require

// A path's cover: one quad, its box (every point of the path, control points too, so the whole fan or stroke
// lies inside it), through the path's transform. Painted where the stencil the path left is not zero.

#include "common.glsl"

layout(location = 0) in vec4 inBox;   // x0 y0 x1 y1, in the path's units

layout(location = 0) out vec2 local;

const vec2 corners[6] = vec2[](vec2(0.0, 0.0), vec2(1.0, 0.0), vec2(1.0, 1.0), vec2(0.0, 0.0), vec2(1.0, 1.0), vec2(0.0, 1.0));

void main()
{
    local = mix(inBox.xy, inBox.zw, corners[gl_VertexIndex]);
    gl_Position = clip(transformed(pc.m0, pc.m1, local));
}
