---
okf_version: "0.2"
---

# jovian/venusian-vulkan

* [Driver](architecture/driver.md) - the 'vulkan' GPU driver on topside's GPU contracts: VulkanGpuDriver, VulkanDevice and what it makes, the recorded render pass, the copy pass, the swap target over a lent surface, the slot spelling, the formats, the suite's shaders, and what was measured.

# Runbooks

* [Testing](runbooks/testing.md) - on the card, pixels read through ext-posi, one test file at a time; nothing presents.

# Deprecated

* [Engine](architecture/engine.md) - The earlier `vulkan` drawing engine: choosing a graphics card, the render pass, a frame's images, and pixel memory given by a device copy into mapped memory.
* [Shaders](architecture/shaders.md) - The earlier engine's shader debt.
* [Paths](design/paths.md) - Draft for the earlier engine: how it would draw paths, paints, clips and groups.
