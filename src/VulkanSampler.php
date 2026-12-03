<?php

namespace Jovian\Rendering\Vulkan;

use VkSampler;
use Surface\Contracts\Gpu\Sampler;

/** A Vulkan sampler. */
class VulkanSampler implements Sampler
{
    public function __construct(
        public readonly VulkanDevice $device,
        public readonly VkSampler $sampler,
    ) {}

    public function release(): void
    {
        vkDestroySampler($this->device->device, $this->sampler, 0);
    }
}
