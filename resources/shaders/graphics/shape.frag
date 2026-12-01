#version 450
#extension GL_GOOGLE_include_directive : require

// How much of each pixel the shape covers. A rect: along each of its axes, how far the pixel's centre is inside
// in pixels, plus a half, clamped; the two multiplied. Any other shape: from its distance, a pixel whose centre
// is d pixels inside covered 0.5 + d, clamped. Measured on the Pi's V3D, the rect's way costs a fraction of the
// distance's, and nearly every shape the demos draw is a rect.

#include "common.glsl"

layout(location = 0) in vec2 local;
layout(location = 1) flat in vec4 box;
layout(location = 2) flat in vec2 shape;
layout(location = 3) flat in vec4 colour;
layout(location = 4) flat in float record;
layout(location = 5) flat in vec4 toScreen;
layout(location = 6) flat in vec2 pixel;

layout(location = 0) out vec4 outColour;

float boxDistance(vec2 p, vec2 half_)
{
    vec2 q = abs(p) - half_;
    return length(max(q, 0.0)) + min(max(q.x, q.y), 0.0);
}

// The direction the box's distance grows in, a unit vector: away from the nearest side, or the nearest corner.
vec2 boxGradient(vec2 p, vec2 half_)
{
    vec2 q = abs(p) - half_;
    vec2 s = vec2(p.x < 0.0 ? -1.0 : 1.0, p.y < 0.0 ? -1.0 : 1.0);
    if (q.x > 0.0 || q.y > 0.0) {
        return normalize(max(q, 0.0)) * s;
    }
    return q.x > q.y ? vec2(s.x, 0.0) : vec2(0.0, s.y);
}

// Distance to an ellipse, to first order: its implicit function over that function's gradient.
float ellipseDistance(vec2 p, vec2 radii)
{
    float k0 = length(p / radii);
    float k1 = length(p / (radii * radii));
    return k1 > 0.0 ? k0 * (k0 - 1.0) / k1 : -min(radii.x, radii.y);
}

vec2 ellipseGradient(vec2 p, vec2 radii)
{
    vec2 g = p / (radii * radii);
    return dot(g, g) > 0.0 ? normalize(g) : vec2(1.0, 0.0);
}

void main()
{
    vec2 half_ = box.zw;
    vec2 p = local - box.xy;
    float kind = shape.x;
    float coverage;
    if (kind < 0.5) {
        vec2 inside = clamp((half_ - abs(p)) / pixel + 0.5, 0.0, 1.0);
        coverage = inside.x * inside.y;
    } else {
        float d;
        vec2 gradient;
        if (kind < 1.5) {
            float r = clamp(shape.y, 0.0, min(half_.x, half_.y));
            d = boxDistance(p, half_ - r) - r;
            gradient = boxGradient(p, half_ - r);
        } else {
            float e = ellipseDistance(p, half_);
            d = kind < 2.5 ? e : abs(e) - shape.y * 0.5;
            gradient = ellipseGradient(p, half_);
        }
        // the distance in pixels: its gradient in the shape's units, taken to the screen
        float perPixel = length(mat2(toScreen.xy, toScreen.zw) * gradient);
        coverage = clamp(0.5 - d / max(perPixel, 1e-6), 0.0, 1.0);
    }
    outColour = (record < 0.0 ? premultiplied(colour) : shade(colour, record, local)) * coverage;
}
