<?php

namespace Jovian\Rendering\Vulkan;

use VkImageBlit;
use VkSubmitInfo;
use VkSurfaceKHR;
use VkSwapchainKHR;
use VkPresentInfoKHR;
use VkSemaphoreCreateInfo;
use VkImageMemoryBarrier;
use VkSwapchainCreateInfoKHR;
use Surface\Contracts\Gpu\Device;
use Surface\Contracts\Gpu\Texture;
use Surface\Contracts\Gpu\SwapTarget;
use Surface\Contracts\Gpu\GpuException;
use Surface\Contracts\Gpu\TextureFormat;

/**
 * A surface the driver made over a lent place, and a swapchain on it. The swapchain's images have the size the
 * surface reports, its owner's; it is made again when Vulkan says it is out of date or its size changed.
 */
class VulkanSwapTarget implements SwapTarget
{
    protected ?VkSwapchainKHR $swapchain = null;

    /** @var list<\VkImage> */
    protected array $images = [];

    protected int $width = 0;

    protected int $height = 0;

    public function __construct(
        protected readonly VulkanDevice $device,
        public readonly VkSurfaceKHR $surface,
        protected readonly int $native,
    ) {}

    public function device(): Device
    {
        return $this->device;
    }

    public function format(): TextureFormat
    {
        return VulkanFormats::texture($this->native) ?? throw new GpuException("The surface's format {$this->native} is neither RGBA8 nor BGRA8.");
    }

    /**
     * Acquires the next image, copies what fits of the texture into it on the card, from the first row's first texel,
     * and presents it. False, and nothing acquired, when the surface has no size or Vulkan says the swapchain is out of
     * date; it is made again for the next present.
     */
    public function present(Texture $texture): bool
    {
        $this->device->mine($texture);
        /** @var VulkanTexture $texture */
        if ($texture->format() !== $this->format()) {
            throw GpuException::formatNotPresented($texture->format(), $this->format());
        }
        if (! $this->ready()) {
            return false;
        }
        $device = $this->device->device;
        VulkanDevice::check(vkCreateSemaphore($device, new VkSemaphoreCreateInfo(), 0, $acquired), 'vkCreateSemaphore');
        VulkanDevice::check(vkCreateSemaphore($device, new VkSemaphoreCreateInfo(), 0, $copied), 'vkCreateSemaphore');
        try {
            $result = vkAcquireNextImageKHR($device, $this->swapchain, PHP_INT_MAX, $acquired, null, $index);
            if ($result === VK_ERROR_OUT_OF_DATE_KHR) {
                $this->forget();

                return false;
            }
            if ($result !== VK_SUCCESS && $result !== VK_SUBOPTIMAL_KHR) {
                throw new GpuException("vkAcquireNextImageKHR() answered {$result}.");
            }
            $image = $this->images[$index];
            [$width, $height] = $texture->size();
            $commands = $this->device->begin();
            $this->layout($commands, $image, VK_IMAGE_LAYOUT_UNDEFINED, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL);
            $blit = new VkImageBlit();
            $blit->srcSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
            $blit->srcSubresource->layerCount = 1;
            $blit->dstSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
            $blit->dstSubresource->layerCount = 1;
            $blit->srcOffsets = [new \VkOffset3D(), $this->corner(min($width, $this->width), min($height, $this->height))];
            $blit->dstOffsets = [new \VkOffset3D(), $this->corner(min($width, $this->width), min($height, $this->height))];
            vkCmdBlitImage($commands, $texture->image, VK_IMAGE_LAYOUT_GENERAL, $image, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 1, [$blit], VK_FILTER_NEAREST);
            $this->layout($commands, $image, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, VK_IMAGE_LAYOUT_PRESENT_SRC_KHR);
            VulkanDevice::check(vkEndCommandBuffer($commands), 'vkEndCommandBuffer');
            $submit = new VkSubmitInfo();
            $submit->waitSemaphoreCount = 1;
            $submit->pWaitSemaphores = [$acquired];
            $submit->pWaitDstStageMask = [VK_PIPELINE_STAGE_TRANSFER_BIT];
            $submit->commandBufferCount = 1;
            $submit->pCommandBuffers = [$commands];
            $submit->signalSemaphoreCount = 1;
            $submit->pSignalSemaphores = [$copied];
            VulkanDevice::check(vkQueueSubmit($this->device->queue, 1, [$submit], null), 'vkQueueSubmit');
            $present = new VkPresentInfoKHR();
            $present->waitSemaphoreCount = 1;
            $present->pWaitSemaphores = [$copied];
            $present->swapchainCount = 1;
            $present->pSwapchains = [$this->swapchain];
            $present->pImageIndices = [$index];
            $shown = vkQueuePresentKHR($this->device->queue, $present);
            VulkanDevice::check(vkQueueWaitIdle($this->device->queue), 'vkQueueWaitIdle');
            vkFreeCommandBuffers($device, $this->device->pool(), 1, [$commands]);
            if ($shown === VK_ERROR_OUT_OF_DATE_KHR || $shown === VK_SUBOPTIMAL_KHR) {
                $this->forget();
            } elseif ($shown !== VK_SUCCESS) {
                throw new GpuException("vkQueuePresentKHR() answered {$shown}.");
            }

            return true;
        } finally {
            vkDestroySemaphore($device, $acquired, 0);
            vkDestroySemaphore($device, $copied, 0);
        }
    }

    public function release(): void
    {
        $this->forget();
        vkDestroySurfaceKHR($this->device->instance, $this->surface, 0);
    }

    /** Makes the swapchain at the surface's size when there is none; false when the surface has no size. */
    protected function ready(): bool
    {
        $physical = $this->device->physical;
        VulkanDevice::check(vkGetPhysicalDeviceSurfaceCapabilitiesKHR($physical, $this->surface, $capabilities), 'vkGetPhysicalDeviceSurfaceCapabilitiesKHR');
        $width = $capabilities->currentExtent->width;
        $height = $capabilities->currentExtent->height;
        if ($width === 0 || $height === 0) {
            return false;
        }
        if (! is_null($this->swapchain) && $width === $this->width && $height === $this->height) {
            return true;
        }
        if (($capabilities->supportedUsageFlags & VK_IMAGE_USAGE_TRANSFER_DST_BIT) === 0) {
            throw new GpuException('The surface takes no copy into its images (VK_IMAGE_USAGE_TRANSFER_DST_BIT).');
        }
        $info = new VkSwapchainCreateInfoKHR();
        $info->surface = $this->surface;
        $info->minImageCount = max($capabilities->minImageCount, 2);
        $info->imageFormat = $this->native;
        $info->imageColorSpace = VK_COLOR_SPACE_SRGB_NONLINEAR_KHR;
        $info->imageExtent->width = $width;
        $info->imageExtent->height = $height;
        $info->imageArrayLayers = 1;
        $info->imageUsage = VK_IMAGE_USAGE_TRANSFER_DST_BIT;
        $info->imageSharingMode = VK_SHARING_MODE_EXCLUSIVE;
        $info->preTransform = $capabilities->currentTransform;
        $info->compositeAlpha = VK_COMPOSITE_ALPHA_OPAQUE_BIT_KHR;
        $info->presentMode = VK_PRESENT_MODE_FIFO_KHR;
        $info->clipped = true;
        $info->oldSwapchain = $this->swapchain;
        VulkanDevice::check(vkCreateSwapchainKHR($this->device->device, $info, 0, $swapchain), 'vkCreateSwapchainKHR');
        $this->forget();
        $this->swapchain = $swapchain;
        vkGetSwapchainImagesKHR($this->device->device, $swapchain, $count, null);
        vkGetSwapchainImagesKHR($this->device->device, $swapchain, $count, $images);
        $this->images = $images;
        $this->width = $width;
        $this->height = $height;

        return true;
    }

    protected function forget(): void
    {
        if (! is_null($this->swapchain)) {
            vkDeviceWaitIdle($this->device->device);
            vkDestroySwapchainKHR($this->device->device, $this->swapchain, 0);
            $this->swapchain = null;
            $this->images = [];
        }
    }

    protected function corner(int $x, int $y): \VkOffset3D
    {
        $corner = new \VkOffset3D();
        $corner->x = $x;
        $corner->y = $y;
        $corner->z = 1;

        return $corner;
    }

    protected function layout(\VkCommandBuffer $commands, \VkImage $image, int $from, int $to): void
    {
        $barrier = new VkImageMemoryBarrier();
        $barrier->srcAccessMask = VK_ACCESS_MEMORY_WRITE_BIT;
        $barrier->dstAccessMask = VK_ACCESS_MEMORY_READ_BIT | VK_ACCESS_MEMORY_WRITE_BIT;
        $barrier->oldLayout = $from;
        $barrier->newLayout = $to;
        $barrier->srcQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $barrier->dstQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $barrier->image = $image;
        $barrier->subresourceRange->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $barrier->subresourceRange->levelCount = 1;
        $barrier->subresourceRange->layerCount = 1;
        vkCmdPipelineBarrier($commands, VK_PIPELINE_STAGE_ALL_COMMANDS_BIT, VK_PIPELINE_STAGE_ALL_COMMANDS_BIT, 0, 0, [], 0, [], 1, [$barrier]);
    }
}
