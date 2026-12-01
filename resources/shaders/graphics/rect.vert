#version 450
#extension GL_GOOGLE_include_directive : require

// One rect a solid colour an instance: the leanest shape there is, and the one drawn most. Its quad is the box
// grown by a pixel along each axis on screen; the fragment shader covers each pixel by how far it is inside.

#include "common.glsl"

layout(location = 0) in vec4 inM0;    // a b c d
layout(location = 1) in vec4 inM1;    // e f
layout(location = 2) in vec4 inBox;   // x y width height
layout(location = 3) in vec4 inColour;

layout(location = 0) out vec2 local;
layout(location = 1) flat out vec4 box;     // centre x y, half width, half height
layout(location = 2) flat out vec2 pixel;   // the rect's units a pixel along its x and its y
layout(location = 3) flat out vec4 colour;  // multiplied by its alpha

const vec2 corners[6] = vec2[](vec2(0.0, 0.0), vec2(1.0, 0.0), vec2(1.0, 1.0), vec2(0.0, 0.0), vec2(1.0, 1.0), vec2(0.0, 1.0));

void main()
{
    mat2 rate = transpose(inverse(mat2(inM0.xy, inM0.zw)));
    pixel = vec2(length(rate[0]), length(rate[1]));
    vec2 grow = vec2(1.0 / max(length(inM0.xy), 1e-6), 1.0 / max(length(inM0.zw), 1e-6));
    local = mix(inBox.xy - grow, inBox.xy + inBox.zw + grow, corners[gl_VertexIndex]);
    box = vec4(inBox.xy + inBox.zw * 0.5, inBox.zw * 0.5);
    colour = premultiplied(inColour);
    gl_Position = clip(transformed(inM0, inM1, local));
}
