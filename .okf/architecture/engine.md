---
type: Module
title: Engine
description: The vulkan drawing engine - a graphics card chosen and the software device refused, one render pass that clears, a frame that is an image on the card, and pixel memory given by a device copy into a buffer that stays mapped.
resource: src/Engine/
tags: [vulkan, gpu, engines]
status: draft
generated: { by: claude-sonnet/5.5, at: 2026-11-30T04:34:51Z }
sources:
  - id: engine
    resource: src/Engine/VulkanEngine.php
    title: VulkanEngine
  - id: device
    resource: src/Engine/VulkanDevice.php
    title: VulkanDevice
  - id: frame
    resource: src/Engine/VulkanFrame.php
    title: VulkanFrame
  - id: readback
    resource: src/Engine/VulkanReadback.php
    title: VulkanReadback
---

# The pieces

| Class | What it is |
|---|---|
| `VulkanEngine` | Topside's `Engine`; makes frames and keeps them until each is released[^engine] |
| `VulkanDevice` | instance, graphics card, logical device, graphics queue, command pool, the render pass[^device] |
| `VulkanRenderPass` | colour and stencil cleared at the start, resolved into the frame's image |
| `VulkanFrame` | Topside's `Frame`: the frame's images, framebuffer, one command buffer and its fence[^frame] |
| `VulkanReadback` | the mapped host buffer that is `PixelMemory`'s owner[^readback] |
| `VulkanSceneReader` | walks a draw list |

# Choosing the card

* The instance has no surface extension: the engine opens no window. `VK_KHR_portability_enumeration` is enabled where listed, with its create flag; the device enables the portability subset where listed.
* `VulkanDevice::choose()` takes what Vulkan lists (name, device type, first graphics queue family) and the configured name. With no name it takes the first device that is not `VK_PHYSICAL_DEVICE_TYPE_CPU` and has a graphics queue. A software device is refused by name, whether config names it or it is all there is.

# A frame

| Image | Format | Samples | Ends the pass in |
|---|---|---|---|
| the frame's image | B8G8R8A8_UNORM | 1 | TRANSFER_SRC_OPTIMAL |
| colour (with more than one sample) | B8G8R8A8_UNORM | `vulkan.engine.samples`, capped by the card | COLOR_ATTACHMENT_OPTIMAL |
| stencil | S8_UINT, else D24_UNORM_S8_UINT, else D32_SFLOAT_S8_UINT | as the colour | DEPTH_STENCIL_ATTACHMENT_OPTIMAL |

* Each `draw()` is one render pass that clears both attachments and resolves. Nothing of the last draw stays. A new frame runs the pass once, so a frame never drawn is transparent.
* A submission is not waited for. The next `draw()`, `give()` or `release()` waits the frame's fence.
* `VulkanSceneReader` refuses a picture whose `bounds()` is not null before the frame is touched.

# Pixel memory

`give(PixelMemory::class)` records `vkCmdCopyImageToBuffer` and a transfer-to-host buffer barrier, submits, waits, and calls `vkInvalidateMappedMemoryRanges`. The buffer is made on the first `give()`, host visible (cached and coherent preferred), and mapped for as long as it lives; the address is `vkMapMemory`'s. No pixel passes through PHP. `PixelMemory` is BGRA, premultiplied, stride `width × 4`.

# Lifetimes

* The engine holds each frame until `release()`. A frame holds the device; the readback holds the device. `release()` on a frame leaves a given `PixelMemory` good, since its owner holds the readback.
* At the end of a script PHP can destroy the device first: it releases the frames and readbacks made on it before it destroys the Vulkan device.

[^engine]: src/Engine/VulkanEngine.php
[^device]: src/Engine/VulkanDevice.php
[^frame]: src/Engine/VulkanFrame.php
[^readback]: src/Engine/VulkanReadback.php
