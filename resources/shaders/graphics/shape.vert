#version 450
#extension GL_GOOGLE_include_directive : require

// One shape an instance: a rect, round rect, ellipse or stroked ellipse. Its quad is its box grown by a pixel
// (and by half the stroke for a stroked ellipse), so the fragment shader can work out the edge. What is the
// same for every pixel of the shape is worked out here, once a vertex: its centre and half size, and how its
// distances read on screen.

#include "common.glsl"

layout(location = 0) in vec4 inM0;    // a b c d
layout(location = 1) in vec4 inM1;    // e f, kind (0 rect 1 round rect 2 ellipse 3 stroked ellipse), its number
layout(location = 2) in vec4 inBox;   // x y width height
layout(location = 3) in vec4 inColour;
layout(location = 4) in vec4 inPaint;

layout(location = 0) out vec2 local;
layout(location = 1) flat out vec4 box;       // centre x y, half width, half height
layout(location = 2) flat out vec2 shape;     // kind, its number
layout(location = 3) flat out vec4 colour;
layout(location = 4) flat out float record;
layout(location = 5) flat out vec4 toScreen;  // transpose(inverse(J)), column by column: a distance gradient in the shape's units to its change a pixel
layout(location = 6) flat out vec2 pixel;     // the shape's units a pixel along its x and its y

const vec2 corners[6] = vec2[](vec2(0.0, 0.0), vec2(1.0, 0.0), vec2(1.0, 1.0), vec2(0.0, 0.0), vec2(1.0, 1.0), vec2(0.0, 1.0));

void main()
{
    vec2 corner = corners[gl_VertexIndex];
    mat2 rate = transpose(inverse(mat2(inM0.xy, inM0.zw)));
    toScreen = vec4(rate[0], rate[1]);
    pixel = vec2(length(rate[0]), length(rate[1]));
    float stroke = inM1.z > 2.5 ? inM1.w * 0.5 : 0.0;
    // the quad: the box, a pixel out along each axis on screen
    vec2 grow = vec2(1.0 / max(length(inM0.xy), 1e-6), 1.0 / max(length(inM0.zw), 1e-6)) + stroke;
    local = mix(inBox.xy - grow, inBox.xy + inBox.zw + grow, corner);
    box = vec4(inBox.xy + inBox.zw * 0.5, inBox.zw * 0.5);
    shape = inM1.zw;
    colour = inColour;
    record = inPaint.x;
    gl_Position = clip(transformed(inM0, inM1, local));
}
