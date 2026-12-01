<?php

namespace Jovian\Rendering\Vulkan\Presenters;

use Jovian\Rendering\Vulkan\Graphics\VulkanDevice;
use Jovian\Rendering\Vulkan\Graphics\VulkanPresentation;
use Surface\Contracts\Graphics\GraphicsException;
use VkCommandBuffer;
use VkExtent2D;
use VkImage;
use VkImageBlit;
use VkImageMemoryBarrier;
use VkOffset3D;
use VkPresentInfoKHR;
use VkSemaphore;
use VkSemaphoreCreateInfo;
use VkSurfaceKHR;
use VkSwapchainCreateInfoKHR;
use VkSwapchainKHR;

/**
 * A swapchain on a surface a presenter reached on a stage, and the frames shown in it. Where the surface comes
 * from is the presenter's (a subclass); showing is the same everywhere: one blit on the GPU from the frame into
 * the swapchain's next image, on the queue the frame was drawn on, presented without waiting. Nothing comes
 * back to the CPU.
 */
abstract class Swapchain implements VulkanPresentation
{
    protected ?VkSurfaceKHR $surface = null;

    protected ?VkSwapchainKHR $swapchain = null;

    protected int $format = 0;

    protected int $colourSpace = 0;

    /** @var list<VkImage> */
    protected array $images = [];

    /** @var array{int, int} */
    protected array $extent = [0, 0];

    protected int $mode = VK_PRESENT_MODE_FIFO_KHR;

    /** @var list<array{VkSemaphore, VkSemaphore}> pairs free to use: acquired, and drawn into */
    protected array $semaphores = [];

    /** @var list<VkSemaphore> */
    protected array $made = [];

    protected bool $released = false;

    protected function __construct(protected readonly VulkanDevice $device) {}

    /**
     * The surface as the stage's platform has it now, or null while it has none yet. When it hands another one
     * than before, the swapchain is made again on it.
     *
     * @throws GraphicsException
     */
    abstract protected function reach(): ?VkSurfaceKHR;

    /** What the presenter added to the stage, sized to the stage again. */
    abstract protected function place(): void;

    /** Takes away what the presenter added to the stage, and the surface where it is the presenter's to destroy. */
    abstract protected function detach(): void;

    public function show(VkImage $image, int $width, int $height): bool
    {
        if ($this->released) {
            return false;
        }
        $this->place();
        $surface = $this->reach();
        if (is_null($surface)) {
            return false;
        }
        if ($surface !== $this->surface) {
            $this->drop();
            $this->choose($surface);
            $this->surface = $surface;
        }
        $this->fit($width, $height);
        $vk = $this->device->device;

        [$acquired, $drawn] = $this->pair();
        $result = vkAcquireNextImageKHR($vk, $this->swapchain, 0, $acquired, null, $index);
        if ($result !== VK_SUCCESS && $result !== VK_SUBOPTIMAL_KHR) {
            $this->semaphores[] = [$acquired, $drawn];
            if ($result === VK_ERROR_OUT_OF_DATE_KHR) {
                $this->extent = [0, 0];
            }
            if (in_array($result, [VK_ERROR_OUT_OF_DATE_KHR, VK_NOT_READY, VK_TIMEOUT], true)) {
                return false;
            }
            VulkanDevice::ok($result, 'vkAcquireNextImageKHR');
        }
        $target = $this->images[$index];

        $commands = $this->device->commands();
        self::barrier($commands, $target, VK_IMAGE_LAYOUT_UNDEFINED, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 0, VK_ACCESS_TRANSFER_WRITE_BIT, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_TRANSFER_BIT);
        $blit = new VkImageBlit();
        foreach ([$blit->srcSubresource, $blit->dstSubresource] as $layers) {
            $layers->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
            $layers->layerCount = 1;
        }
        $blit->srcOffsets = [new VkOffset3D(), self::corner($width, $height)];
        $blit->dstOffsets = [new VkOffset3D(), self::corner(...$this->extent)];
        vkCmdBlitImage($commands, $image, VK_IMAGE_LAYOUT_TRANSFER_SRC_OPTIMAL, $target, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 1, [$blit], VK_FILTER_LINEAR);
        self::barrier($commands, $target, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, VK_IMAGE_LAYOUT_PRESENT_SRC_KHR, VK_ACCESS_TRANSFER_WRITE_BIT, 0, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_BOTTOM_OF_PIPE_BIT);
        // the pair is free again once the GPU has finished this
        $this->device->submit($acquired, VK_PIPELINE_STAGE_TRANSFER_BIT, $drawn, function () use ($acquired, $drawn): void {
            $this->semaphores[] = [$acquired, $drawn];
        });

        $present = new VkPresentInfoKHR();
        $present->waitSemaphoreCount = 1;
        $present->pWaitSemaphores = [$drawn];
        $present->swapchainCount = 1;
        $present->pSwapchains = [$this->swapchain];
        $present->pImageIndices = [$index];
        $result = vkQueuePresentKHR($this->device->queue, $present);
        if ($result === VK_ERROR_OUT_OF_DATE_KHR) {
            $this->extent = [0, 0];

            return false;
        }
        if ($result !== VK_SUBOPTIMAL_KHR) {
            VulkanDevice::ok($result, 'vkQueuePresentKHR');
        }

        return true;
    }

    /** Once the GPU has finished with them: the swapchain, its semaphores, and what was added to the stage. */
    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        $this->device->sync();
        $this->drop();
        foreach ($this->made as $semaphore) {
            vkDestroySemaphore($this->device->device, $semaphore, 0);
        }
        [$this->made, $this->semaphores] = [[], []];
        $this->detach();
        $this->surface = null;
    }

    /**
     * The format, colour space and present mode for $surface: a four-byte unsigned-normalised format the blit
     * converts into; a mode that never waits for the display where the surface has one.
     *
     * @throws GraphicsException When the engine's queue cannot present there, or no format fits.
     */
    protected function choose(VkSurfaceKHR $surface): void
    {
        $physical = $this->device->physical;
        vkGetPhysicalDeviceSurfaceSupportKHR($physical, $this->device->family, $surface, $supported);
        $supported || throw new GraphicsException("[vulkan] {$this->device->gpu} cannot present to the surface the stage's platform made.");
        vkGetPhysicalDeviceSurfaceFormatsKHR($physical, $surface, $count, null);
        vkGetPhysicalDeviceSurfaceFormatsKHR($physical, $surface, $count, $formats);
        $this->format = 0;
        foreach ([VK_FORMAT_B8G8R8A8_UNORM, VK_FORMAT_R8G8B8A8_UNORM] as $wanted) {
            foreach ($formats ?? [] as $format) {
                if ($this->format === 0 && $format->format === $wanted) {
                    [$this->format, $this->colourSpace] = [$format->format, $format->colorSpace];
                }
            }
        }
        $this->format !== 0 || throw new GraphicsException('[vulkan] The stage\'s surface offers no BGRA8 or RGBA8 format.');
        vkGetPhysicalDeviceSurfacePresentModesKHR($physical, $surface, $count, null);
        vkGetPhysicalDeviceSurfacePresentModesKHR($physical, $surface, $count, $modes);
        $this->mode = VK_PRESENT_MODE_FIFO_KHR;
        foreach ([VK_PRESENT_MODE_MAILBOX_KHR, VK_PRESENT_MODE_IMMEDIATE_KHR] as $mode) {
            if ($this->mode === VK_PRESENT_MODE_FIFO_KHR && in_array($mode, $modes ?? [], true)) {
                $this->mode = $mode;
            }
        }
    }

    /** The swapchain destroyed once nothing submitted still writes its images; the surface is kept. */
    protected function drop(): void
    {
        if (is_null($this->swapchain)) {
            return;
        }
        $this->device->sync();
        vkDestroySwapchainKHR($this->device->device, $this->swapchain, 0);
        [$this->swapchain, $this->images, $this->extent] = [null, [], [0, 0]];
    }

    /**
     * A swapchain the surface's size, or the frame's where the surface leaves it to the swapchain: made again
     * when that changes.
     *
     * @throws GraphicsException
     */
    protected function fit(int $width, int $height): void
    {
        vkGetPhysicalDeviceSurfaceCapabilitiesKHR($this->device->physical, $this->surface, $capabilities);
        $current = $capabilities->currentExtent;
        $extent = $current->width === 0xFFFFFFFF ? [$width, $height] : [$current->width, $current->height];
        if ($extent === $this->extent && ! is_null($this->swapchain)) {
            return;
        }
        if ($extent[0] < 1 || $extent[1] < 1) {
            return;
        }
        $info = new VkSwapchainCreateInfoKHR();
        $info->surface = $this->surface;
        $count = max(3, $capabilities->minImageCount);
        $info->minImageCount = $capabilities->maxImageCount > 0 ? min($count, $capabilities->maxImageCount) : $count;
        $info->imageFormat = $this->format;
        $info->imageColorSpace = $this->colourSpace;
        $info->imageExtent = new VkExtent2D();
        [$info->imageExtent->width, $info->imageExtent->height] = $extent;
        $info->imageArrayLayers = 1;
        $info->imageUsage = VK_IMAGE_USAGE_TRANSFER_DST_BIT;
        $info->imageSharingMode = VK_SHARING_MODE_EXCLUSIVE;
        $info->preTransform = $capabilities->currentTransform;
        $supported = $capabilities->supportedCompositeAlpha;
        $info->compositeAlpha = ($supported & VK_COMPOSITE_ALPHA_OPAQUE_BIT_KHR) !== 0 ? VK_COMPOSITE_ALPHA_OPAQUE_BIT_KHR : $supported & -$supported;
        $info->presentMode = $this->mode;
        $info->clipped = true;
        $info->oldSwapchain = $this->swapchain;
        $vk = $this->device->device;
        $this->device->sync();
        VulkanDevice::ok(vkCreateSwapchainKHR($vk, $info, 0, $swapchain), 'vkCreateSwapchainKHR');
        if (! is_null($this->swapchain)) {
            vkDestroySwapchainKHR($vk, $this->swapchain, 0);
        }
        $this->swapchain = $swapchain;
        VulkanDevice::ok(vkGetSwapchainImagesKHR($vk, $swapchain, $count, null), 'vkGetSwapchainImagesKHR');
        VulkanDevice::ok(vkGetSwapchainImagesKHR($vk, $swapchain, $count, $images), 'vkGetSwapchainImagesKHR');
        $this->images = $images;
        $this->extent = $extent;
    }

    /**
     * Two semaphores nothing submitted is using.
     *
     * @return array{VkSemaphore, VkSemaphore}
     *
     * @throws GraphicsException
     */
    protected function pair(): array
    {
        if ($this->semaphores !== []) {
            return array_shift($this->semaphores);
        }
        $pair = [];
        for ($i = 0; $i < 2; $i++) {
            VulkanDevice::ok(vkCreateSemaphore($this->device->device, new VkSemaphoreCreateInfo(), 0, $semaphore), 'vkCreateSemaphore');
            $pair[] = $this->made[] = $semaphore;
        }

        return $pair;
    }

    private static function corner(int $width, int $height): VkOffset3D
    {
        $far = new VkOffset3D();
        [$far->x, $far->y, $far->z] = [$width, $height, 1];

        return $far;
    }

    private static function barrier(VkCommandBuffer $commands, VkImage $image, int $old, int $new, int $srcAccess, int $dstAccess, int $srcStage, int $dstStage): void
    {
        $barrier = new VkImageMemoryBarrier();
        $barrier->srcAccessMask = $srcAccess;
        $barrier->dstAccessMask = $dstAccess;
        $barrier->oldLayout = $old;
        $barrier->newLayout = $new;
        $barrier->srcQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $barrier->dstQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $barrier->image = $image;
        $barrier->subresourceRange->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $barrier->subresourceRange->levelCount = 1;
        $barrier->subresourceRange->layerCount = 1;
        vkCmdPipelineBarrier($commands, $srcStage, $dstStage, 0, 0, [], 0, [], 1, [$barrier]);
    }
}
