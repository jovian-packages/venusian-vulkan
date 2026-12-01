---
okf_version: "0.2"
---

# jovian/venusian-vulkan

* [Engine](architecture/engine.md) - The `vulkan` drawing engine: choosing a graphics card, the render pass, a frame's images, and pixel memory given by a device copy into mapped memory.
* [Shaders](architecture/shaders.md) - The shader debt: every shader file in the package, its language, how it is compiled, and what the engine will do with it.

# Design

* [Paths](design/paths.md) - Draft: how the engine will draw paths, paints, clips and groups, the bindings it needs, and how path data reaches the card.

# Runbooks

* [Testing](runbooks/testing.md) - Pest on the machine's graphics card under ZTS PHP, from a workbench copy with path repositories.
