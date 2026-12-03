# AGENTS.md

1. Bindings are ext-vulkan's, 1:1. This package holds the driver, never Vulkan calls ext-vulkan does not bind.
2. The driver answers topside's GPU contracts and decides nothing for an engine: no shader of its own, no draw list.
3. Tests run on the card and read chosen pixels through ext-posi, the suite's alone. No suite presents or opens a window, and nothing depends on the machine's screens. The suite's shaders are GLSL in `tests/Shaders`, compiled with `glslangValidator -V` into the `.spv` committed beside each.
4. No window or toolkit code here, and no other library's extension: a place is lent as a surface create-info by a stager's or toolkit's package.
5. Publish prep is part of done: README examples run, `.okf` validated.
