<?php

namespace Jovian\Engines\Vulkan;

/**
 * What the engine added to the platform object a stage lent it, and shows frames through on the
 * GPU: a swapchain (macOS, Qt) or a chain of dmabuf exports a toolkit composites (GTK).
 *
 * @internal
 */
interface VulkanPresenter
{
    /**
     * Shows $frame. False when it could not be shown this time (nothing free to show it in, or the
     * platform not ready yet); the next frame tries again.
     *
     * @throws VulkanException
     */
    public function show(VulkanFramebuffer $frame, float $scale): bool;

    /** Takes away what the engine added to the stage. Only once the GPU has finished with it. */
    public function release(): void;
}
