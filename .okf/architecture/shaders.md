---
type: Register
title: Shaders
description: The shader debt - every shader file in the package, its language, how it is compiled, and whether the engine keeps, changes, adds or drops it. Each is in one GPU API's language, compiled by hand, until a shader service holds them.
resource: resources/shaders/
tags: [vulkan, shaders, debt]
status: draft
generated: { by: claude-sonnet/5.5, at: 2026-11-30T04:34:51Z }
sources:
  - id: engines
    resource: https://github.com/VenusianPHP/topside
    title: Topside's engines design, "Shaders are a debt"
---

# The debt

Every shader here is in one GPU API's language, compiled by hand, and belongs to one package. Until there is a shader service, each is a fork that cannot move to another GPU API. The service owes one place shaders are kept, compiled and cross-compiled for each GPU API, and it takes in the shaders that already exist, hand-written ones included.[^engines] It has its own design, owed before a second GPU API gets an engine.

No script, no build step and no cross-compiler: no extension binds one. The engine loads no shader file today.

# The table

"What happens" is what the [paths design](/design/paths.md) does with each file.

| File | Language | Compiled today | What happens | Why |
|---|---|---|---|---|
| `drawer/copy.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the removed CPU drawer's |
| `drawer/copy.vert` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the removed CPU drawer's |
| `drawer/fill.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the removed CPU drawer's |
| `drawer/fill.vert` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the removed CPU drawer's |
| `engine/blend.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/box_blur.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/color_matrix.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/composite.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/copy.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/cover.vert` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/displace.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/field.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/filter.glsl` | GLSL | included by other shaders; no `.spv` of its own | drop | the rejected engine's; no code loads it |
| `engine/flood.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/grab.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/gradient.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/image.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/kawase_down.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/kawase_up.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/kernel_blur.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/noise.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/oval.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/pane.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/place.vert` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/raycast_hits.comp` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/raycast_view.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/roundbox.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/shade.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/sheet.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/solid.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/spiral_blur.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/table.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/unpack.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `engine/unpremultiply.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's; no code loads it |
| `filter.frag` | GLSL 450 | `glslangValidator -V -g` by hand; `.spv` committed | drop | the rejected engine's or its presenting's; no code loads it |
| `filter.vert` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's or its presenting's; no code loads it |
| `glass.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's or its presenting's; no code loads it |
| `graphics/common.glsl` | GLSL | included by other shaders; no `.spv` of its own | change | the push block and the segment and paint records; the transform and spread functions stay |
| `graphics/cover.vert` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | change | the cover over a path box, and the whole-frame quad for clips and groups |
| `graphics/paint.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | change | solid colour, linear and radial gradients, spreads, Topside's ramp rule |
| `graphics/path.vert` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | change | fans a fill or clip into the stencil from segment records; chord count per curve |
| `graphics/rect.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | no rect instruction exists |
| `graphics/rect.vert` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | no rect instruction exists |
| `graphics/shape.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | no shape instruction exists |
| `graphics/shape.vert` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | no shape instruction exists |
| `graphics/stroke.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | round edges become triangles; a stroke writes the stencil with no fragment shader |
| `graphics/stroke.vert` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | change | chords, joins and caps as triangles, so their edges are multisampled |
| `show.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's or its presenting's; no code loads it |
| `show.vert` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | drop | the rejected engine's or its presenting's; no code loads it |
| `venusian.frag` | GLSL 450 | `glslangValidator -V -g` by hand; `.spv` committed | drop | the rejected engine's or its presenting's; no code loads it |
| `venusian.vert` | GLSL 450 | `glslangValidator -V -g` by hand; `.spv` committed | drop | the rejected engine's or its presenting's; no code loads it |
| `graphics/paths.comp` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | add | decodes path bytes into segment records on the card |
| `graphics/dash.comp` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | add | cuts a dashed stroke into pieces and writes its indirect draw |
| `graphics/layer.frag` | GLSL 450 | `glslangValidator -V` by hand; `.spv` committed | add | composites a group's layer at its opacity |

[^engines]: Topside's engines design
