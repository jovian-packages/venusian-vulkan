// What every Graphics shader shares: the push constants, the frame's gradients, the transform and the paint.

// size: the frame in pixels. steps: chords a curve is cut into. m0, m1: the transform (a b c d, e f), a point
// (x, y) going to (a x + c y + e, b x + d y + f). m1.z: half a stroke's width. colour: straight RGBA 0..1.
// paint.x: where the paint's gradient starts in paints[], or below 0 for the colour.
layout(push_constant) uniform Push {
    vec2 size;
    float steps;
    float unused;
    vec4 m0;
    vec4 m1;
    vec4 colour;
    vec4 paint;
} pc;

// A gradient: (kind 0 linear 1 radial, spread 0 pad 1 repeat 2 reflect, stop count, 0), then its geometry
// (x0 y0 x1 y1, or cx cy radius 0), then each stop as (offset 0 0 0) and its straight RGBA.
layout(std430, set = 0, binding = 0) readonly buffer Paints {
    vec4 paints[];
};

vec2 transformed(vec4 m0, vec4 m1, vec2 p)
{
    return vec2(m0.x * p.x + m0.z * p.y + m1.x, m0.y * p.x + m0.w * p.y + m1.y);
}

// Frame pixels, top left 0 0, to Vulkan's clip space, whose y runs down as the frame's does.
vec4 clip(vec2 pixel)
{
    return vec4(pixel / pc.size * 2.0 - 1.0, 0.0, 1.0);
}

// A segment at t: kind 0 a line p0 p1, 1 a quadratic p0 p1 p2, 2 a cubic p0 p1 p2 p3.
vec2 segment(float kind, vec4 a, vec4 b, float t)
{
    vec2 p0 = a.xy;
    vec2 p1 = a.zw;
    vec2 p2 = b.xy;
    vec2 p3 = b.zw;
    if (kind < 0.5) {
        return mix(p0, p1, t);
    }
    float u = 1.0 - t;
    if (kind < 1.5) {
        return u * u * p0 + 2.0 * u * t * p1 + t * t * p2;
    }
    return u * u * u * p0 + 3.0 * u * u * t * p1 + 3.0 * u * t * t * p2 + t * t * t * p3;
}

vec4 premultiplied(vec4 c)
{
    return vec4(c.rgb * c.a, c.a);
}

float spread(float t, float how)
{
    if (how < 0.5) {
        return clamp(t, 0.0, 1.0);
    }
    if (how < 1.5) {
        return t - floor(t);
    }
    float m = t - 2.0 * floor(t / 2.0);
    return m > 1.0 ? 2.0 - m : m;
}

// The paint at a point in the shape's own units, multiplied by its alpha. Between two stops the colours are
// mixed multiplied by their alpha.
vec4 shade(vec4 colour, float record, vec2 local)
{
    if (record < 0.0) {
        return premultiplied(colour);
    }
    int g = int(record + 0.5);
    vec4 head = paints[g];
    vec4 geometry = paints[g + 1];
    float t;
    if (head.x < 0.5) {
        vec2 d = geometry.zw - geometry.xy;
        t = dot(local - geometry.xy, d) / dot(d, d);
    } else {
        t = length(local - geometry.xy) / geometry.z;
    }
    t = spread(t, head.y);
    int count = int(head.z + 0.5);
    int first = g + 2;
    if (t <= paints[first].x) {
        return premultiplied(paints[first + 1]);
    }
    for (int i = 0; i < count - 1; i++) {
        float from = paints[first + 2 * i].x;
        float to = paints[first + 2 * i + 2].x;
        if (t <= to) {
            float u = to > from ? (t - from) / (to - from) : 1.0;
            return mix(premultiplied(paints[first + 2 * i + 1]), premultiplied(paints[first + 2 * i + 3]), u);
        }
    }
    return premultiplied(paints[first + 2 * (count - 1) + 1]);
}
