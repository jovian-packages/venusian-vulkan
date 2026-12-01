---
type: Design
title: Paths
description: Draft awaiting approval - how the vulkan engine draws curves, fills, strokes, clips, group opacity and gradients with its own shaders, keeps an unchanged picture on the card, the bindings it uses, and how path and instruction data reach the card without PHP packing them.
resource: src/Engine/
tags: [vulkan, shaders, design]
status: draft
generated: { by: claude-sonnet/5.5, at: 2026-11-30T04:34:51Z }
sources:
  - id: engines
    resource: https://github.com/VenusianPHP/topside
    title: Topside's engines design
  - id: path-layout
    resource: https://github.com/php-io-extensions/drawlist
    title: ext-drawlist, DrawPath's packed layout
---

# Kept pictures

* For each `Picture` a frame keeps, keyed by the picture and its `revision()`: its segment records and instruction records on the card, and one secondary command buffer that draws them. An unchanged picture costs one `vkCmdExecuteCommands` on a redraw, and no PHP work per segment or instruction. A picture that left the tree is dropped.
* The secondary buffer reads the transform of the groups above from a small buffer of the picture's own, which the primary updates before the pass begins. It is recorded again when the clip depth above it or the frame's size changes.
* The pass is begun with `VK_SUBPASS_CONTENTS_SECONDARY_COMMAND_BUFFERS`, so group clips and composites are secondary buffers too.

# Attachments

The stencil format becomes a depth-stencil one (`D24_UNORM_S8_UINT` or `D32_SFLOAT_S8_UINT`). The 8 stencil bits count winding; **the depth value of each sample is its clip depth**, 0 where the pass begins.

# Curves

`paths.comp` writes one record a drawable segment, 48 bytes of 32-bit floats: `p0 p1 p2 p3`, the subpath's start (the fan's pivot), `kind` (line, quadratic, cubic), `flags` (joined to the one before, first and last of an open subpath, closes the subpath), with the index of the segment it joins and the length run along the subpath. It walks each path in order; paths run in parallel.

`path.vert` and `stroke.vert` cut a curve into chords. Each curve's chord count comes from Wang's formula on its control points through the transform, under the budget `curve_steps` (config); the draw has the budget's vertices and the unused ones collapse.

# Fills

Stencil, then cover, one instruction at a time, in order.

| Step | Shaders | Stencil | Depth |
|---|---|---|---|
| fan | `path.vert`, no fragment shader | non-zero: front increment-wrap, back decrement-wrap; even-odd: invert bit 0 | test EQUAL the clip depth, no write |
| cover over `Outline::bounds()` | `cover.vert`, `paint.frag` | paint where not 0 (even-odd: bit 0), and zero it | off |

Winding counts wrap at 256.

# Strokes

| Step | Shaders | Stencil | Depth |
|---|---|---|---|
| chords, joins, caps | `stroke.vert`, no fragment shader | replace with 1 | test EQUAL the clip depth, no write |
| cover over the bounds grown by `reach()` | `cover.vert`, `paint.frag` | paint where not 0, and zero it | off |

* Triangles are built in the path's own units and go through the transform, as SVG strokes do. The stencil paints each sample once, however many triangles cover it.
* Chord: a quad half the width to each side.
* Joins, between a segment and the one it joins, and where a closed subpath closes: bevel is one triangle; miter adds the tip when `1 / sin(θ / 2)` is at most the miter limit, else it is a bevel; round is a fan of arc triangles.
* Caps, at both ends of an open subpath and of every dash: butt adds nothing; square a quad of half the width; round a half disc of arc triangles. Arcs are triangles, so their edges are multisampled.
* A subpath with no length is a dot under a round or square cap.
* **Dashes:** `dash.comp` walks each subpath with the pattern, starting it again for each subpath at `dashOffset()`, and writes straight pieces with their joins and ends, and a `VkDrawIndirectCommand`. A first dispatch counts the pieces; the host reads that one number after its fence, sizes the buffer, and the second dispatch writes. This happens when a picture is built, not on a redraw.

# Clip to path

For a clip at depth `d` (`clip()` in a picture, or a group's clip, through the group's own transform):

1. Fan the clip path into the stencil as a fill, depth test EQUAL `d`.
2. Whole frame (`cover.vert`, no fragment shader): where the stencil is not 0, write depth `d + 1` and zero the stencil.

Dropping back to depth `d`, at `restore()` or on leaving a group: one whole-frame draw writes depth `d` where the depth is greater. It needs no clip path again, so nesting has no limit that matters and a kept picture never redraws a clip above it.

A fill or stroke fans only where the depth is `d`, so it paints inside every clip at once, per sample.

`clip()` carries no fill rule; the engine takes non-zero, SVG's `clip-rule` default.

# Group opacity

* Enter, in this order: the group's transform; its clip, pushed on the target outside it; then, with opacity below 1, a layer.
* A layer is colour, depth-stencil and resolved images of its own at the frame's size, kept per nesting level and used again by siblings. The pass around it ends with colour and depth-stencil stored, and is begun again afterwards with them loaded. The layer's pass clears to transparent, at clip depth 0.
* Leave: end the layer's pass; in the pass around it, `cover.vert` over the whole frame with `layer.frag` blends the resolved layer, its colour and alpha times the opacity, where the depth is the clip depth there. So a clip outside the layer applies once, to the group as a whole, and a clip inside it applies inside it.
* Then the group's clip is dropped. Opacity 0 skips the subtree.

# Gradients and spreads

`paint.frag` takes the point in the path's units. Linear: `t = dot(p − p0, p1 − p0) / |p1 − p0|²`. Radial: `t = |p − c| / r`. Pad clamps, repeat takes the fraction, reflect folds over 2. Then Topside's ramp rule (`Gradient`): the entry `floor(t × 255 + ½)`, straight RGBA interpolated between the stops per channel and rounded to a byte, then multiplied by alpha.

# Data per instruction

| Instruction | Data |
|---|---|
| fill | segments and their count; bounds; fill rule; transform; paint |
| stroke | segments and their count; bounds, reach; width, cap, join, miter limit; dash pattern and offset; transform; paint |
| clip | segments and their count; transform |
| group composite | opacity |
| solid paint | 4 components |
| gradient paint | kind, spread, 4 or 3 geometry numbers, stop count, 5 numbers a stop |

Small fixed numbers go in push constants (`maxPushConstantsSize` is at least 128). Gradient stops and dash patterns go in storage buffers.

# How the data reaches the card

**Open: Angel decides.** No PHP code packs path points or other data for the card.

## Path segments

* `Outline` gives `ops()`, a PHP list, and `bounds()`. Neither is bytes. `DrawPath::packed()` in ext-drawlist is bytes built in C, which `Outline` does not give, and it gives them as a PHP string.
* The engine needs one call a path that puts its bytes at an address, and tells how many bytes and how many drawable segments it wrote (the count is the draw's instance count): in `Outline`, `copyTo(int $address, int $capacity)`, over a new ext-drawlist method of `DrawPath`.
* The address is in a buffer the engine mapped with `vkMapMemory`. **No Vulkan call takes the bytes**, none is changed for it, and there is no 65,536-byte limit and no PHP string. `vkFlushMappedMemoryRanges` is bound.
* `vkCmdUpdateBuffer` is no good for this even in an address form: its size is a multiple of 4 and at most 65,536, and a packed segment is 17, 33, 49 or 1 bytes.
* **64-bit floats are not used as they are.** An Apple M1 Pro through MoltenVK answers false for `shaderFloat64`. `paths.comp` reads 32-bit words, shifts for the unaligned values, and makes each 32-bit float from the two words of its double. It needs neither `shaderFloat64` nor `shaderInt64`.
* The packed layout can stay as it is.
* **The `php` recorder** holds its paths as PHP arrays: nothing native can give their bytes. The engines design has each engine read both recorders, and this engine cannot draw a `php` recorder's path without PHP packing it.

## The other numbers

`Matrix::toArray()`, `SolidPaint::components()`, `GradientPaint::geometry()` and `stops()`, `StrokeStyle::dashes()` and `bounds()` give PHP numbers. `vkCmdPushConstants($pValues)` and `vkCmdUpdateBuffer($pData)` take a list of floats, written as 32-bit floats in C (whole numbers below 2²⁴ stay exact, so kinds and counts go the same way). An instruction's numbers go as the list its operand gives. Path points do not go this way: that is PHP work for every segment.

# Bindings

Checked against `stubs/`, which is what is bound, and `bindings.json`, which records no function. Every call, struct member and constant this design uses is bound in ext-vulkan, with these among them:

```php
function vkCmdExecuteCommands(VkCommandBuffer $commandBuffer, int $commandBufferCount, array $pCommandBuffers): void {}
function vkCmdDrawIndirect(VkCommandBuffer $commandBuffer, VkBuffer $buffer, int $offset, int $drawCount, int $stride): void {}
function vkCmdPushConstants(VkCommandBuffer $commandBuffer, VkPipelineLayout $layout, int $stageFlags, int $offset, int $size, string|int|array $pValues): void {}
function vkCmdUpdateBuffer(VkCommandBuffer $commandBuffer, VkBuffer $dstBuffer, int $dstOffset, int $dataSize, string|int|array $pData): void {}
```

Not a Vulkan call: reading a few bytes at a mapped address. The dash count needs it, and so do the tests' pixel assertions.

Outside ext-vulkan: `DrawPath` writing its packed bytes at an address.

# Cost

A picture is built once per revision: PHP then makes one call a recorded instruction from `replay()`, one `copyTo()` a path, and the instruction's Vulkan calls. A redraw of unchanged pictures makes a few calls a picture and none per segment. Every timing splits PHP time from the time in the Vulkan calls, at 500 and 10,000 fills, first draw and redraw.
