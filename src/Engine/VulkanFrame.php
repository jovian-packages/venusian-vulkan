<?php

namespace Jovian\Rendering\Vulkan\Engine;

use Closure;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\Engines\Frame;
use Surface\Engines\PixelMemory;
use Surface\Graphics\DrawList;
use VkClearColorValue;
use VkClearDepthStencilValue;
use VkClearValue;
use VkCommandBuffer;
use VkCommandBufferAllocateInfo;
use VkCommandBufferBeginInfo;
use VkFence;
use VkFenceCreateInfo;
use VkFramebuffer;
use VkFramebufferCreateInfo;
use VkImage;
use VkImageView;
use VkRect2D;
use VkRenderPassBeginInfo;
use VkSubmitInfo;

/**
 * An image on the graphics card, and what draws into it. A draw clears it and draws the whole list; it is
 * submitted and not waited for. Its pixels reach host memory only when give() is called: the card copies them
 * into a buffer that stays mapped, and PixelMemory carries that address. PHP reads and writes no pixel.
 */
final class VulkanFrame implements Frame
{
    private readonly VkImage $image;

    /** @var list<array{VkImage, \VkDeviceMemory}> */
    private array $images = [];

    /** @var list<VkImageView> */
    private array $views = [];

    private readonly VkFramebuffer $framebuffer;

    private readonly VkCommandBuffer $commands;

    private readonly VkFence $fence;

    private bool $busy = false;

    private ?VulkanReadback $readback = null;

    private bool $released = false;

    /**
     * @internal
     *
     * @param Closure(self): void $onRelease
     *
     * @throws EngineException
     */
    public function __construct(
        private readonly VulkanDevice $device,
        private readonly int $width,
        private readonly int $height,
        private readonly float $scale,
        private readonly Closure $onRelease,
    ) {
        $pass = $device->pass;
        $vk = $device->device;

        [$image] = $this->images[] = $device->image($width, $height, $pass->format, VK_SAMPLE_COUNT_1_BIT,
            VK_IMAGE_USAGE_COLOR_ATTACHMENT_BIT | VK_IMAGE_USAGE_TRANSFER_SRC_BIT);
        $this->image = $image;
        $imageView = $this->views[] = $device->view($image, $pass->format, VK_IMAGE_ASPECT_COLOR_BIT);
        [$stencil] = $this->images[] = $device->image($width, $height, $pass->stencilFormat, $pass->samples,
            VK_IMAGE_USAGE_DEPTH_STENCIL_ATTACHMENT_BIT);
        $stencilView = $this->views[] = $device->view($stencil, $pass->stencilFormat, $pass->stencilAspect());
        $attachments = [$imageView, $stencilView];
        if ($pass->samples > 1) {
            [$colour] = $this->images[] = $device->image($width, $height, $pass->format, $pass->samples,
                VK_IMAGE_USAGE_COLOR_ATTACHMENT_BIT);
            $colourView = $this->views[] = $device->view($colour, $pass->format, VK_IMAGE_ASPECT_COLOR_BIT);
            $attachments = [$colourView, $stencilView, $imageView];
        }

        $info = new VkFramebufferCreateInfo();
        $info->renderPass = $pass->handle;
        $info->attachmentCount = count($attachments);
        $info->pAttachments = $attachments;
        $info->width = $width;
        $info->height = $height;
        $info->layers = 1;
        VulkanDevice::ok(vkCreateFramebuffer($vk, $info, 0, $framebuffer), 'vkCreateFramebuffer');
        $this->framebuffer = $framebuffer;

        $allocate = new VkCommandBufferAllocateInfo();
        $allocate->commandPool = $device->pool;
        $allocate->level = VK_COMMAND_BUFFER_LEVEL_PRIMARY;
        $allocate->commandBufferCount = 1;
        VulkanDevice::ok(vkAllocateCommandBuffers($vk, $allocate, $buffers), 'vkAllocateCommandBuffers');
        $this->commands = $buffers[0];
        VulkanDevice::ok(vkCreateFence($vk, new VkFenceCreateInfo(), 0, $fence), 'vkCreateFence');
        $this->fence = $fence;
        $device->made($this);

        // A frame never drawn gives transparent pixels.
        $this->submit(fn (VkCommandBuffer $commands) => $this->pass($commands));
    }

    public function size(): array
    {
        return [$this->width, $this->height];
    }

    public function scale(): float
    {
        return $this->scale;
    }

    /**
     * The frame is cleared to transparent and the list drawn on it.
     *
     * @throws EngineException When a picture of the list draws something: the engine draws no path.
     */
    public function draw(DrawList $list): array
    {
        $this->held();
        $list->read(new VulkanSceneReader());
        $this->submit(fn (VkCommandBuffer $commands) => $this->pass($commands));

        return [];
    }

    public function gives(): array
    {
        return [PixelMemory::class];
    }

    /**
     * The frame as pixels in host memory: blue, green, red, alpha, colour multiplied by alpha, rows top down with
     * no padding. The memory is the same on each call and holds what the last call copied into it; the
     * PixelMemory's owner keeps it, past the frame's release too.
     */
    public function give(string $form): PixelMemory
    {
        $form === PixelMemory::class || throw EngineException::formNotGiven($form, $this->gives());
        $this->held();
        $this->readback ??= new VulkanReadback($this->device, $this->width, $this->height);
        $this->submit(fn (VkCommandBuffer $commands) => $this->readback->copy($commands, $this->image));
        $this->wait();
        $this->readback->invalidate();

        return new PixelMemory(
            address: $this->readback->address,
            width: $this->width,
            height: $this->height,
            stride: $this->readback->stride,
            order: $this->readback->order,
            premultiplied: true,
            owner: $this->readback,
        );
    }

    /** Waits for the card, then destroys the frame's images. Pixel memory already given stays with its owner. */
    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->wait();
        $this->released = true;
        $this->readback = null;
        $vk = $this->device->device;
        vkDestroyFence($vk, $this->fence, 0);
        vkFreeCommandBuffers($vk, $this->device->pool, 1, [$this->commands]);
        vkDestroyFramebuffer($vk, $this->framebuffer, 0);
        foreach ($this->views as $view) {
            vkDestroyImageView($vk, $view, 0);
        }
        foreach ($this->images as [$image, $memory]) {
            vkDestroyImage($vk, $image, 0);
            vkFreeMemory($vk, $memory, 0);
        }
        [$this->views, $this->images] = [[], []];
        ($this->onRelease)($this);
    }

    public function __destruct()
    {
        $this->release();
    }

    /** @throws EngineException */
    private function held(): void
    {
        $this->released && throw new EngineException('[vulkan] This frame was released.');
    }

    /** Records one render pass over the whole frame, which clears it. */
    private function pass(VkCommandBuffer $commands): void
    {
        $pass = $this->device->pass;
        $area = new VkRect2D();
        $area->extent->width = $this->width;
        $area->extent->height = $this->height;
        $colour = new VkClearValue();
        $colour->color = new VkClearColorValue();
        $colour->color->float32 = [0.0, 0.0, 0.0, 0.0];
        $stencil = new VkClearValue();
        $stencil->depthStencil = new VkClearDepthStencilValue();
        $clears = $pass->samples > 1 ? [$colour, $stencil, $colour] : [$colour, $stencil];
        $begin = new VkRenderPassBeginInfo();
        $begin->renderPass = $pass->handle;
        $begin->framebuffer = $this->framebuffer;
        $begin->renderArea = $area;
        $begin->clearValueCount = count($clears);
        $begin->pClearValues = $clears;
        vkCmdBeginRenderPass($commands, $begin, VK_SUBPASS_CONTENTS_INLINE);
        vkCmdEndRenderPass($commands);
    }

    /**
     * Records $record into the frame's command buffer, once the card is done with what it held, and submits it.
     *
     * @param Closure(VkCommandBuffer): mixed $record
     *
     * @throws EngineException
     */
    private function submit(Closure $record): void
    {
        $this->wait();
        VulkanDevice::ok(vkResetCommandBuffer($this->commands, 0), 'vkResetCommandBuffer');
        $begin = new VkCommandBufferBeginInfo();
        $begin->flags = VK_COMMAND_BUFFER_USAGE_ONE_TIME_SUBMIT_BIT;
        VulkanDevice::ok(vkBeginCommandBuffer($this->commands, $begin), 'vkBeginCommandBuffer');
        $record($this->commands);
        VulkanDevice::ok(vkEndCommandBuffer($this->commands), 'vkEndCommandBuffer');
        $submit = new VkSubmitInfo();
        $submit->commandBufferCount = 1;
        $submit->pCommandBuffers = [$this->commands];
        VulkanDevice::ok(vkResetFences($this->device->device, 1, [$this->fence]), 'vkResetFences');
        VulkanDevice::ok(vkQueueSubmit($this->device->queue, 1, [$submit], $this->fence), 'vkQueueSubmit');
        $this->busy = true;
    }

    /** @throws EngineException */
    private function wait(): void
    {
        if (! $this->busy) {
            return;
        }
        VulkanDevice::ok(vkWaitForFences($this->device->device, 1, [$this->fence], true, PHP_INT_MAX), 'vkWaitForFences');
        $this->busy = false;
    }
}
