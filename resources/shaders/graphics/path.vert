#version 450
#extension GL_GOOGLE_include_directive : require

// One segment of a path an instance, fanned from its subpath's first point: a line is one triangle, a curve
// pc.steps triangles, each from the pivot to one chord. Drawn into the stencil, then again to cover it.

#include "common.glsl"

layout(location = 0) in vec4 inA;     // p0 p1
layout(location = 1) in vec4 inB;     // p2 p3
layout(location = 2) in vec4 inMeta;  // pivot x y, kind (0 line 1 quadratic 2 cubic)

layout(location = 0) out vec2 local;

void main()
{
    int triangle = gl_VertexIndex / 3;
    int corner = gl_VertexIndex % 3;
    float chords = inMeta.z < 0.5 ? 1.0 : pc.steps;
    local = corner == 0 ? inMeta.xy : segment(inMeta.z, inA, inB, float(triangle + corner - 1) / chords);
    gl_Position = clip(transformed(pc.m0, pc.m1, local));
}
