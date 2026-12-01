---
type: Runbook
title: Testing
description: Pest on the machine's graphics card under ZTS PHP, from a workbench copy with path repositories to topside and the framework; never vendor in the repo root.
resource: tests/
tags: [vulkan, moltenvk, pest]
status: draft
generated: { by: claude-sonnet/5.5, at: 2026-11-30T04:34:51Z }
sources:
  - id: pest
    resource: tests/Pest.php
    title: tests/Pest.php
---

# Steps

* The suite needs ext-vulkan and a graphics card; the `c` recorder's cases need ext-drawlist.[^pest]
* Workbench, never the repo root: copy the package without `vendor/`, `.git` and lock files to `<scratch>/jovian/venusian-vulkan`, beside links `<scratch>/venusian/topside` and `<scratch>/venusian/framework`. There, `composer config repositories.topside '{"type": "path", "url": "../../venusian/topside"}'`, the same for `framework`, and `composer update`.
* Mac: `XDEBUG_MODE=off zhp vendor/bin/pest`.
* `phpunit.xml` runs `tests/Engine`. `tests/Presenters` and `tests/present.php` belong to the presenters, which the engine does not use.
* The software device refusal is tested on `VulkanDevice::choose()` with listed devices, since a Mac lists no software device.
* A pixel assertion reads single pixels at chosen points through `at(PixelMemory $memory, int $x, int $y)`, the four bytes in memory order. No test reads a whole frame, and the package reads none.
* After: delete the workbench. The repo keeps no `vendor/` and no lock file.

[^pest]: tests/Pest.php
