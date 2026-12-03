// A vertex at its position, moved by its instance's offset: vertex buffer 0 for each vertex, 1 for each instance.
#version 450

layout(location = 0) in vec2 position;
layout(location = 1) in vec2 offset;

void main() {
    gl_Position = vec4(position + offset, 0.0, 1.0);
}
