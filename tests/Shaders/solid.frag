// The color in the fragment stage's uniform block 0: set 3, binding 0, as SDL's GPU API lays a fragment block out.
#version 450

layout(set = 3, binding = 0) uniform Color {
    vec4 color;
};

layout(location = 0) out vec4 result;

void main() {
    result = color;
}
