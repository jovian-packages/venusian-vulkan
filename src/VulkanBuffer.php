<?php

namespace Jovian\Rendering\Vulkan;

use VkBuffer;
use VkDeviceMemory;
use Surface\Contracts\Gpu\Buffer;

/** A Vulkan buffer in the card's own memory. */
class VulkanBuffer implements Buffer
{
    public function __construct(
        public readonly VulkanDevice $device,
        public readonly VkBuffer $buffer,
        public readonly VkDeviceMemory $memory,
        protected readonly int $length,
    ) {}

    public function length(): int
    {
        return $this->length;
    }

    public function release(): void
    {
        vkDestroyBuffer($this->device->device, $this->buffer, 0);
        vkFreeMemory($this->device->device, $this->memory, 0);
    }
}
