<?php

namespace Jovian\Rendering\Vulkan;

use VkBufferImageCopy;
use VkMemoryToImageCopy;
use VkCopyMemoryToImageInfo;
use Surface\Engines\PixelMemory;
use Surface\Contracts\Gpu\Buffer;
use Surface\Contracts\Gpu\Texture;
use Surface\Contracts\Gpu\CopyPass;
use Surface\Contracts\Gpu\GpuException;

/**
 * A copy pass, recorded into its batch. upload() writes the caller's bytes with vkCmdUpdateBuffer, in pieces of at
 * most 65,536 bytes, Vulkan's limit for one call. pixels() is a host image copy, at once, where the device has it, and
 * otherwise a staging buffer written the same way and copied into the texture; either reads the memory at its stride,
 * to the last row's last pixel.
 */
class VulkanCopyPass implements CopyPass
{
    public function __construct(
        protected readonly VulkanDevice $device,
        protected readonly VulkanCommands $commands,
    ) {}

    public function upload(int $address, int $length, Buffer $into, int $offset = 0): void
    {
        if ($length % 4 !== 0 || $offset % 4 !== 0) {
            throw GpuException::uploadNotInFours($length, $offset);
        }
        $this->device->mine($into);
        /** @var VulkanBuffer $into */
        $this->write($into->buffer, $offset, $address, $length);
    }

    public function pixels(PixelMemory $from, Texture $into, int $x = 0, int $y = 0): void
    {
        if ($from->stride % 4 !== 0) {
            throw GpuException::strideNotInPixels($from->stride);
        }
        $this->device->mine($into);
        /** @var VulkanTexture $into */
        if (! $this->device->reads($into->format(), $from->format)) {
            throw GpuException::pixelsNotInOrder($from->format, $into->format());
        }
        [$width, $height] = $into->size();
        if ($x < 0 || $y < 0 || $x + $from->width > $width || $y + $from->height > $height) {
            throw GpuException::pixelsDoNotFit($from->width, $from->height, $x, $y, $width, $height);
        }
        if ($into->hostCopy) {
            $region = new VkMemoryToImageCopy();
            $region->pHostPointer = $from->address;
            $region->memoryRowLength = intdiv($from->stride, 4);
            $region->memoryImageHeight = $from->height;
            $this->place($region, $from, $x, $y);
            $copy = new VkCopyMemoryToImageInfo();
            $copy->dstImage = $into->image;
            $copy->dstImageLayout = VK_IMAGE_LAYOUT_GENERAL;
            $copy->regionCount = 1;
            $copy->pRegions = [$region];
            VulkanDevice::check(vkCopyMemoryToImage($this->device->device, $copy), 'vkCopyMemoryToImage');

            return;
        }
        $length = $from->stride * ($from->height - 1) + $from->width * 4;
        [$staging, $memory] = $this->device->rawBuffer($length, VK_BUFFER_USAGE_TRANSFER_SRC_BIT | VK_BUFFER_USAGE_TRANSFER_DST_BIT, VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT);
        $device = $this->device->device;
        $this->commands->afterwards(function () use ($device, $staging, $memory): void {
            vkDestroyBuffer($device, $staging, 0);
            vkFreeMemory($device, $memory, 0);
        });
        $this->write($staging, 0, $from->address, $length);
        $this->device->barrier($this->commands->buffer);
        $region = new VkBufferImageCopy();
        $region->bufferRowLength = intdiv($from->stride, 4);
        $region->bufferImageHeight = $from->height;
        $this->place($region, $from, $x, $y);
        vkCmdCopyBufferToImage($this->commands->buffer, $staging, $into->image, VK_IMAGE_LAYOUT_GENERAL, 1, [$region]);
    }

    public function end(): void
    {
        $this->device->barrier($this->commands->buffer);
    }

    /** Writes $length bytes at $address into $buffer at $offset, in pieces of at most 65,536 bytes. */
    protected function write(\VkBuffer $buffer, int $offset, int $address, int $length): void
    {
        for ($done = 0; $done < $length; $done += 65536) {
            $piece = min(65536, $length - $done);
            vkCmdUpdateBuffer($this->commands->buffer, $buffer, $offset + $done, $piece, $address + $done);
        }
    }

    protected function place(VkBufferImageCopy|VkMemoryToImageCopy $region, PixelMemory $from, int $x, int $y): void
    {
        $region->imageSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $region->imageSubresource->layerCount = 1;
        $region->imageOffset->x = $x;
        $region->imageOffset->y = $y;
        $region->imageExtent->width = $from->width;
        $region->imageExtent->height = $from->height;
        $region->imageExtent->depth = 1;
    }
}
