#version 450
#extension GL_GOOGLE_include_directive : require

// One segment of a stroke an instance, cut into chords (one for a line, pc.steps for a curve). Each chord is
// twelve vertices: a quad half the width either side of it, ends cut square, then a square around its start
// that the fragment shader rounds into a join. The first chord's join is drawn only where the segment
// follows another (meta.y); kind 3 is a join alone, at p0.

#include "common.glsl"

layout(location = 0) in vec4 inA;     // p0 p1
layout(location = 1) in vec4 inB;     // p2 p3
layout(location = 2) in vec4 inMeta;  // kind (0 line 1 quadratic 2 cubic 3 join), whether its start is joined

layout(location = 0) out vec2 local;
layout(location = 1) out vec3 disc;   // offset from the join's centre in half widths, 1 for a join

const vec2 corners[6] = vec2[](vec2(0.0, 0.0), vec2(1.0, 0.0), vec2(1.0, 1.0), vec2(0.0, 0.0), vec2(1.0, 1.0), vec2(0.0, 1.0));

void main()
{
    int chord = gl_VertexIndex / 12;
    int at = gl_VertexIndex % 12;
    float kind = inMeta.x;
    float half_ = pc.m1.z;
    float chords = (kind < 0.5 || kind > 2.5) ? 1.0 : pc.steps;
    vec2 a = kind > 2.5 ? inA.xy : segment(kind, inA, inB, float(chord) / chords);
    vec2 b = kind > 2.5 ? inA.xy : segment(kind, inA, inB, float(chord + 1) / chords);
    vec2 corner = corners[at % 6];
    disc = vec3(0.0);
    if (at < 6) {
        vec2 d = b - a;
        float length_ = length(d);
        if (kind > 2.5 || length_ == 0.0) {
            local = a;
        } else {
            vec2 across = vec2(-d.y, d.x) / length_;
            local = mix(a, b, corner.x) + across * half_ * (corner.y * 2.0 - 1.0);
        }
    } else {
        vec2 offset = corner * 2.0 - 1.0;
        bool joined = chord > 0 || inMeta.y > 0.5;
        local = joined ? a + offset * half_ : a;
        disc = vec3(offset, 1.0);
    }
    gl_Position = clip(transformed(pc.m0, pc.m1, local));
}
