<?php

namespace Jovian\Rendering\Vulkan;

use VkImage;
use VkImageView;
use VkDeviceMemory;
use Surface\Contracts\Gpu\Texture;
use Surface\Contracts\Gpu\TextureFormat;

/**
 * A Vulkan image in the card's own memory, with its view. It is kept in the GENERAL layout between passes and copies,
 * the one layout sampling, copying, host copies and attachments all take.
 */
class VulkanTexture implements Texture
{
    public function __construct(
        public readonly VulkanDevice $device,
        public readonly VkImage $image,
        public readonly VkDeviceMemory $memory,
        public readonly VkImageView $view,
        protected readonly int $width,
        protected readonly int $height,
        protected readonly TextureFormat $format,
        public readonly int $native,
        public readonly int $samples,
        public readonly bool $hostCopy,
    ) {}

    public function size(): array
    {
        return [$this->width, $this->height];
    }

    public function format(): TextureFormat
    {
        return $this->format;
    }

    public function release(): void
    {
        $device = $this->device->device;
        vkDestroyImageView($device, $this->view, 0);
        vkDestroyImage($device, $this->image, 0);
        vkFreeMemory($device, $this->memory, 0);
    }
}
