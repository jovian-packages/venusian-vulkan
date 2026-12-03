---
type: Module
title: Driver
description: The 'vulkan' GPU driver on topside's GPU contracts - VulkanGpuDriver, VulkanDevice and what it makes, the recorded render pass, the copy pass, the swap target over a lent surface, the slot spelling, the formats, the suite's shaders, and what was measured.
resource: src/
tags: [vulkan, gpu]
status: draft
generated: { by: claude-sonnet/5.5, at: 2026-12-03T07:06:04Z }
sources:
  - id: driver
    resource: src/VulkanGpuDriver.php
    title: VulkanGpuDriver
  - id: device
    resource: src/VulkanDevice.php
    title: VulkanDevice
  - id: pass
    resource: src/VulkanRenderPass.php
    title: VulkanRenderPass
  - id: copy
    resource: src/VulkanCopyPass.php
    title: VulkanCopyPass
  - id: target
    resource: src/VulkanSwapTarget.php
    title: VulkanSwapTarget
---

# The pieces

| Piece | What it is |
|---|---|
| `VulkanGpuDriver` | registered as `vulkan` with `Gpu::extend()` from `VenusianVulkanServiceProvider`; checks ext-vulkan, `vkCopyMemoryToImage` and `vkResetDescriptorPool` when it is made; one `VulkanDevice` for the process, made before any place is lent; takes `VkMetalSurfaceCreateInfoEXT`, `VkXlibSurfaceCreateInfoKHR` and `VkWaylandSurfaceCreateInfoKHR`[^driver] |
| `VulkanDevice` | an instance with portability enumeration and the surface extensions where the loader has them; the first physical device that is not a CPU; its first graphics queue; a command pool; host image copy and the swapchain where the device offers them[^device] |
| `VulkanTexture`, `VulkanBuffer`, `VulkanSampler`, `VulkanShader`, `VulkanPipeline` | what the device makes, each released with Vulkan's own calls |
| `VulkanCommands` | one command buffer; `submit()` hands it to the queue, waits for a fence, frees what its passes made and resets its descriptor pool for the next batch |
| `VulkanRenderPass` | a render pass recorded and run at `end()`[^pass] |
| `VulkanCopyPass` | a copy pass recorded into its batch[^copy] |
| `VulkanSwapTarget` | a surface the driver made over a lent place, and its swapchain[^target] |
| `VulkanDownload` | a host-visible buffer a texture was copied into, mapped while it lives: the owner of the memory `read()` answers |
| `VulkanFormats` | each case of topside's GPU enums as Vulkan names it |

# The device

* **Formats:** `RGBA8` is `R8G8B8A8_UNORM`, `BGRA8` is `B8G8R8A8_UNORM`, and `DEPTH_STENCIL` is `D24_UNORM_S8_UINT` when the device takes it as an attachment, else `D32_SFLOAT_S8_UINT`; this Mac's M1 Pro, through MoltenVK, takes only the second. `renders()` asks `vkGetPhysicalDeviceFormatProperties()`.
* **`samples()`** is the largest of 8, 4, 2 and 1 in the device's framebuffer color (or stencil) sample counts. A texture asking more is refused by name.
* **`reads()`**: a copy keeps a texture's bytes, so a color texture is read in its own byte order.
* **Compute:** answered from the queue family's `VK_QUEUE_COMPUTE_BIT`.
* **Textures** are images in the card's memory, kept in the `GENERAL` layout between passes and copies: the one layout sampling, copying, host copies and attachments all take. A single-sample color texture can also be copied, and on a device with host image copy, host-copied.
* **A shader** is a `VkShaderModule` from the `spirv` source and its entry point.
* **A pipeline** is made in `pipeline()` with its layout of four descriptor sets and its pipeline for a pass that does not resolve; the one for a pass that resolves is made the first time such a pass asks. No culling, the front face counter-clockwise as seen on the target with its first row at the top, and the viewport, scissor and stencil reference set by the pass. A refusal is `GpuException::pipelineRefused()` with Vulkan's result.
* **`read()`** copies the texture into a host-visible buffer, rows of width × 4 bytes, top row first, waits, and answers its mapped address as a `PixelMemory` owned by `VulkanDownload`. A multisampled texture is not read.
* **Another device's handles are refused** with `GpuException::anotherDevice()` wherever the driver takes one.

# Slots and orientation

The viewport is of negative height, so +Y of clip space is up and a target's first row is its top; the texture coordinate (0, 0) is the first texel of the first row.

| What a shader binds | Where it is in `spirv` |
|---|---|
| vertex texture slot n, with its sampler | set 0, binding n |
| vertex uniform-block slot n | set 1, binding n |
| fragment texture slot n, with its sampler | set 2, binding n |
| fragment uniform-block slot n | set 3, binding n |
| vertex buffer n | binding n of the vertex input |

This is SDL's GPU API's layout for SPIR-V, so one file serves both drivers.

# The passes

* **A render pass is recorded and run at `end()`.** A uniform block reaches a buffer only by `vkCmdUpdateBuffer`, which Vulkan does not take inside a pass. At `end()` every block is written into one uniform buffer, each at an offset Vulkan's alignment takes; the pass then begins, the viewport and scissor are set to the target, and the calls are issued in order. Each draw allocates its pipeline's four descriptor sets from the batch's pool and binds them. `pipeline()` refuses a pipeline for a pass of another color format, sample count or stencil, by `GpuException::pipelineNotForPass()`. A scissor is cut to the target; a stencil reference is 0 to 255.
* **Render passes** are made once for each shape and load actions; every attachment is `GENERAL` before and after, a stencil target's depth half is neither loaded nor stored, and a multisampled color target is resolved in the pass.
* **A copy pass**: `upload()` writes the caller's bytes into the buffer with `vkCmdUpdateBuffer` in pieces of at most 65,536 bytes, Vulkan's limit for one call. `pixels()` is a host image copy (`vkCopyMemoryToImage`), at once, where the device has it; otherwise the memory is written into a staging buffer the same way and copied into the texture (`vkCmdCopyBufferToImage`). Either reads the memory at its stride, to the last row's last pixel.

# The swap target

`Gpu::target($info)` takes the create-info of a surface: `VkMetalSurfaceCreateInfoEXT` on macOS, `VkXlibSurfaceCreateInfoKHR` or `VkWaylandSurfaceCreateInfoKHR` on Linux. A place is known by its native handles (the layer; the display and window; the display and surface). The driver makes the surface on its instance (`vkCreateMetalSurfaceEXT`, `vkCreateXlibSurfaceKHR`, `vkCreateWaylandSurfaceKHR`), refuses it by name when the device's queue family does not present there, and answers one `VulkanSwapTarget` for each place while it lives, kept weakly. The instance enables each platform's surface extension whose name ext-vulkan defines (`VK_EXT_metal_surface` in a macOS build, `VK_KHR_xlib_surface` and `VK_KHR_wayland_surface` in a Linux one) where the loader offers it. The Linux forms are written and not yet run. `format()` is the first RGBA8 or BGRA8 format the surface offers. `present()` refuses a texture of another device or format; makes the swapchain at the size the surface reports, answering false when it has none; acquires an image, copies what fits of the texture into it on the card from the first row's first texel, and presents it; a swapchain Vulkan reports out of date is made again for the next present. No suite presents.

# Shaders

| File | Language | Belongs to | Compiled |
|---|---|---|---|
| `tests/Shaders/placed.vert` | GLSL 450 | the test suite | `glslangValidator -V` into `placed.vert.spv` |
| `tests/Shaders/covering.vert` | GLSL 450 | the test suite | `glslangValidator -V` into `covering.vert.spv` |
| `tests/Shaders/solid.frag` | GLSL 450 | the test suite | `glslangValidator -V` into `solid.frag.spv` |
| `tests/Shaders/sampled.frag` | GLSL 450 | the test suite | `glslangValidator -V` into `sampled.frag.spv` |

# Measured

`read()` of a whole 1024 × 768 `RGBA8` texture on this Mac's M1 Pro through MoltenVK: best 0.379 ms, median 0.425 ms of 20, zhp with pcov off.

[^driver]: src/VulkanGpuDriver.php
[^device]: src/VulkanDevice.php
[^pass]: src/VulkanRenderPass.php
[^copy]: src/VulkanCopyPass.php
[^target]: src/VulkanSwapTarget.php
