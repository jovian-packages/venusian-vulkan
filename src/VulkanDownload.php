<?php

namespace Jovian\Rendering\Vulkan;

use VkBuffer;
use VkDeviceMemory;

/** A host-visible buffer a texture was copied into, mapped while this object lives: the owner of read()'s memory. */
class VulkanDownload
{
    public function __construct(
        protected readonly VulkanDevice $device,
        protected readonly VkBuffer $buffer,
        protected readonly VkDeviceMemory $memory,
    ) {}

    public function __destruct()
    {
        vkUnmapMemory($this->device->device, $this->memory);
        vkDestroyBuffer($this->device->device, $this->buffer, 0);
        vkFreeMemory($this->device->device, $this->memory, 0);
    }
}
