// The texture at the fragment stage's slot 0 with its sampler: set 2, binding 0, as SDL's GPU API lays it out.
#version 450

layout(set = 2, binding = 0) uniform sampler2D picture;

layout(location = 0) in vec2 uv;
layout(location = 0) out vec4 result;

void main() {
    result = texture(picture, uv);
}
