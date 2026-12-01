<?php

namespace Jovian\Rendering\Vulkan\Engine;

use Surface\Contracts\Engines\ChannelOrder;
use Surface\Contracts\Engines\EngineException;
use VkBuffer;
use VkBufferCreateInfo;
use VkBufferImageCopy;
use VkBufferMemoryBarrier;
use VkCommandBuffer;
use VkDeviceMemory;
use VkImage;
use VkMappedMemoryRange;

/**
 * Host memory a frame's image is copied into: a buffer, mapped for as long as it lives. It is the owner of the
 * PixelMemory a frame gives, so the address stays good while anyone holds it.
 */
final class VulkanReadback
{
    /** The mapped address of the pixels. */
    public readonly int $address;

    /** Bytes from one row to the next. */
    public readonly int $stride;

    /** The order of a pixel's bytes: the frame image's format. */
    public readonly ChannelOrder $order;

    private readonly VkBuffer $buffer;

    private readonly VkDeviceMemory $memory;

    private bool $released = false;

    /**
     * @internal
     *
     * @throws EngineException
     */
    public function __construct(private readonly VulkanDevice $device, private readonly int $width, private readonly int $height)
    {
        $vk = $device->device;
        $this->stride = $width * 4;
        $this->order = ChannelOrder::BGRA;

        $info = new VkBufferCreateInfo();
        $info->size = $this->stride * $height;
        $info->usage = VK_BUFFER_USAGE_TRANSFER_DST_BIT;
        $info->sharingMode = VK_SHARING_MODE_EXCLUSIVE;
        VulkanDevice::ok(vkCreateBuffer($vk, $info, 0, $buffer), 'vkCreateBuffer');
        $this->buffer = $buffer;
        vkGetBufferMemoryRequirements($vk, $buffer, $requirements);
        // Cached memory first: its reader reads it on the CPU.
        $this->memory = $device->allocate($requirements->size, $requirements->memoryTypeBits, [
            VK_MEMORY_PROPERTY_HOST_VISIBLE_BIT | VK_MEMORY_PROPERTY_HOST_CACHED_BIT | VK_MEMORY_PROPERTY_HOST_COHERENT_BIT,
            VK_MEMORY_PROPERTY_HOST_VISIBLE_BIT | VK_MEMORY_PROPERTY_HOST_CACHED_BIT,
            VK_MEMORY_PROPERTY_HOST_VISIBLE_BIT,
        ]);
        VulkanDevice::ok(vkBindBufferMemory($vk, $buffer, $this->memory, 0), 'vkBindBufferMemory');
        VulkanDevice::ok(vkMapMemory($vk, $this->memory, 0, VK_WHOLE_SIZE, 0, $address), 'vkMapMemory');
        $this->address = $address;
        $device->made($this);
    }

    /**
     * Records the card's copy of $image, in TRANSFER_SRC_OPTIMAL, into the buffer, ready for the host to read.
     *
     * @internal
     */
    public function copy(VkCommandBuffer $commands, VkImage $image): void
    {
        $region = new VkBufferImageCopy();
        $region->imageSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $region->imageSubresource->layerCount = 1;
        $region->imageExtent->width = $this->width;
        $region->imageExtent->height = $this->height;
        $region->imageExtent->depth = 1;
        vkCmdCopyImageToBuffer($commands, $image, VK_IMAGE_LAYOUT_TRANSFER_SRC_OPTIMAL, $this->buffer, 1, [$region]);

        $barrier = new VkBufferMemoryBarrier();
        $barrier->srcAccessMask = VK_ACCESS_TRANSFER_WRITE_BIT;
        $barrier->dstAccessMask = VK_ACCESS_HOST_READ_BIT;
        $barrier->srcQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $barrier->dstQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $barrier->buffer = $this->buffer;
        $barrier->size = VK_WHOLE_SIZE;
        vkCmdPipelineBarrier($commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_HOST_BIT, 0, 0, [], 1, [$barrier], 0, []);
    }

    /**
     * Makes what the card wrote visible to the host, where the memory is not coherent.
     *
     * @internal
     *
     * @throws EngineException
     */
    public function invalidate(): void
    {
        $range = new VkMappedMemoryRange();
        $range->memory = $this->memory;
        $range->size = VK_WHOLE_SIZE;
        VulkanDevice::ok(vkInvalidateMappedMemoryRanges($this->device->device, 1, [$range]), 'vkInvalidateMappedMemoryRanges');
    }

    /** @internal Unmaps and frees the memory. */
    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        $vk = $this->device->device;
        vkUnmapMemory($vk, $this->memory);
        vkDestroyBuffer($vk, $this->buffer, 0);
        vkFreeMemory($vk, $this->memory, 0);
    }

    public function __destruct()
    {
        $this->release();
    }
}
