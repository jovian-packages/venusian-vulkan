<?php

namespace Jovian\Engines\Vulkan;

use GdkDmabufTextureBuilder;
use GtkContentFit;
use GtkOverlay;
use GtkPicture;
use VkCommandBuffer;
use VkDeviceMemory;
use VkExportMemoryAllocateInfo;
use VkExternalMemoryImageCreateInfo;
use VkImage;
use VkImageCopy;
use VkImageCreateInfo;
use VkImageMemoryBarrier;
use VkImageSubresource;
use VkMemoryAllocateInfo;
use VkMemoryDedicatedAllocateInfo;
use VkMemoryGetFdInfoKHR;

/**
 * What the vulkan engine adds to an overlay a stage lends it in GTK: a picture of its own over the
 * stage's content, showing each frame as a dmabuf texture. GTK 4 has no place for a foreign
 * swapchain in a widget; a dmabuf it imports is how a GPU's frames reach it without a copy through
 * the CPU, and GTK composites (or hands to the compositor) the very memory the GPU wrote.
 *
 * Each frame is copied on the GPU into an export image: linear, RGBA8, in memory exported as a
 * dmabuf (VK_EXT_external_memory_dma_buf), and released to the queue family outside the instance.
 * Once the GPU has finished the copy (its fence, polled from GLib's main loop, never waited on)
 * GTK is given a texture over it, and holds it until GTK finalizes the texture. Three exports a
 * size: one GTK shows, one being written, one between. With none free a frame is not shown.
 *
 * The overlay, picture and texture are ext-gtk's; closing the exports' descriptors is ext-posi's
 * posix_close(). Neither is a dependency of this package: a GTK stage is presented to only where
 * both are loaded, on Linux.
 */
class GtkPresenter implements VulkanPresenter
{
    /** DRM_FORMAT_XBGR8888: bytes R, G, B, X in memory, as R8G8B8A8_UNORM lays them; the fourth byte is not read (opaque, like a swapchain). */
    public const int FOURCC = 0x34324258;

    /** DRM_FORMAT_MOD_LINEAR. */
    public const int LINEAR = 0;

    protected const int POOL = 3;

    protected const int FREE = 0;

    /** being written by the GPU */
    protected const int WRITING = 1;

    /** written, not yet given to GTK */
    protected const int WRITTEN = 2;

    /** GTK holds a texture over it */
    protected const int HELD = 3;

    protected readonly GtkPicture $picture;

    protected readonly GdkDmabufTextureBuilder $builder;

    /** The queue family the exports are released to: the foreign one where the device has it, else external. */
    protected readonly int $outside;

    /** @var array<int, array{id: int, image: VkImage, memory: VkDeviceMemory, fd: int, stride: int, offset: int, size: array{int, int}, state: int, frame: int, stale: bool}> by id */
    protected array $exports = [];

    /** @var array<int, int> descriptors of exports destroyed while GTK held a texture over them, by export id */
    protected array $orphans = [];

    protected int $made = 0;

    /** Frames handed to the GPU, counted: the newest written is the one GTK is given. */
    protected int $frames = 0;

    /** The GLib source polling the GPU while an export is being written; null when none is. */
    protected ?int $poll = null;

    protected bool $released = false;

    protected function __construct(protected readonly VKLogicalDevice $device, protected readonly GtkOverlay $stage)
    {
        $this->outside = $device->enabled('VK_EXT_queue_family_foreign') ? VK_QUEUE_FAMILY_FOREIGN_EXT : VK_QUEUE_FAMILY_EXTERNAL;
        $this->builder = GdkDmabufTextureBuilder::new();
        $this->builder->setDisplay($stage->getDisplay());
        $this->builder->setFourcc(self::FOURCC);
        $this->builder->setModifier(self::LINEAR);
        $this->builder->setPremultiplied(true);
        $this->builder->setNPlanes(1);
        $this->picture = GtkPicture::new();
        $this->picture->setCanShrink(true);
        $this->picture->setContentFit(GtkContentFit::FILL);
        $this->picture->setHexpand(true);
        $this->picture->setVexpand(true);
        $stage->addOverlay($this->picture);
    }

    /**
     * A picture over $stage, given each frame as a dmabuf texture.
     *
     * @internal
     *
     * @throws VulkanException When the device cannot export dmabufs, GTK's display cannot import a linear XBGR8888 one, or ext-posi is not loaded to close their descriptors.
     */
    public static function over(VKLogicalDevice $device, GtkOverlay $stage): self
    {
        $missing = array_values(array_filter(['VK_KHR_external_memory_fd', 'VK_EXT_external_memory_dma_buf'], fn (string $name): bool => ! $device->enabled($name)));
        if ($missing !== []) {
            throw VulkanException::because($device->modules()['gpu'].' cannot export dmabufs for GTK: it lacks '.implode(' and ', $missing).'.');
        }
        if (! function_exists('posix_close')) {
            throw VulkanException::because('a GTK stage needs ext-posi, to close the dmabuf descriptors handed to GTK (posix_close).');
        }
        if (! $stage->getDisplay()->getDmabufFormats()->contains(self::FOURCC, self::LINEAR)) {
            throw VulkanException::because('GTK\'s display imports no linear XBGR8888 dmabuf (GDK_DISABLE=dmabuf, or a renderer without dmabuf import).');
        }

        return new self($device, $stage);
    }

    public function show(VulkanFramebuffer $frame, float $scale): bool
    {
        if ($this->released) {
            return false;
        }
        $this->device->settle();
        $size = [$frame->width(), $frame->height()];
        $index = $this->free($size);
        if (is_null($index)) {
            return false;
        }
        $export = &$this->exports[$index];

        $commands = $this->device->commands();
        $all = VK_PIPELINE_STAGE_ALL_COMMANDS_BIT;
        $transfer = VK_PIPELINE_STAGE_TRANSFER_BIT;
        $family = $this->device->family();
        // what drew the frame so far; the export's old contents are not kept (written whole), so it is taken from outside as undefined
        self::barrier($commands, $frame->image(), VK_IMAGE_LAYOUT_GENERAL, VK_IMAGE_LAYOUT_GENERAL, VK_ACCESS_MEMORY_WRITE_BIT, VK_ACCESS_TRANSFER_READ_BIT, $all, $transfer);
        self::barrier($commands, $export['image'], VK_IMAGE_LAYOUT_UNDEFINED, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 0, VK_ACCESS_TRANSFER_WRITE_BIT, $transfer, $transfer);

        $copy = new VkImageCopy;
        foreach ([$copy->srcSubresource, $copy->dstSubresource] as $layers) {
            $layers->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
            $layers->layerCount = 1;
        }
        [$copy->extent->width, $copy->extent->height, $copy->extent->depth] = [$size[0], $size[1], 1];
        vkCmdCopyImage($commands, $frame->image(), VK_IMAGE_LAYOUT_GENERAL, $export['image'], VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 1, [$copy]);

        // released to the queue family outside the instance, in the layout an importer reads
        self::barrier($commands, $export['image'], VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, VK_IMAGE_LAYOUT_GENERAL, VK_ACCESS_TRANSFER_WRITE_BIT, 0, $transfer, VK_PIPELINE_STAGE_BOTTOM_OF_PIPE_BIT, $family, $this->outside);
        self::barrier($commands, $frame->image(), VK_IMAGE_LAYOUT_GENERAL, VK_IMAGE_LAYOUT_GENERAL, VK_ACCESS_TRANSFER_READ_BIT, VK_ACCESS_MEMORY_READ_BIT | VK_ACCESS_MEMORY_WRITE_BIT, $transfer, $all);

        $export['state'] = self::WRITING;
        $export['frame'] = ++$this->frames;
        unset($export);
        $this->device->after($commands, fn () => $this->written($index));
        $this->device->submit($commands);
        $this->watch();

        return true;
    }

    /**
     * Takes the picture away and destroys the exports, once the GPU has finished with them. A descriptor GTK
     * still holds stays open until GTK finalizes its texture.
     *
     * @internal
     */
    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;
        if (! is_null($this->poll)) {
            g_source_remove($this->poll);
            $this->poll = null;
        }
        $this->device->sync();
        $this->picture->setPaintable(null);
        $this->stage->removeOverlay($this->picture);
        foreach (array_keys($this->exports) as $index) {
            $this->destroy($index);
        }
    }

    /**
     * A free export of $size, made when fewer than three are; null when every one is in use. Free exports of
     * another size go, and those in use go when they come back.
     *
     * @param array{int, int} $size
     *
     * @throws VulkanException
     */
    protected function free(array $size): ?int
    {
        $found = null;
        $live = 0;
        foreach ($this->exports as $index => $export) {
            if ($export['size'] !== $size) {
                if ($export['state'] === self::FREE) {
                    $this->destroy($index);
                } else {
                    $this->exports[$index]['stale'] = true;
                }

                continue;
            }
            $live++;
            $found ??= $export['state'] === self::FREE ? $index : null;
        }
        if (! is_null($found) || $live >= self::POOL) {
            return $found;
        }

        return $this->make($size);
    }

    /** The GPU has finished writing export $index: the newest written is given to GTK, any older one is free again. */
    protected function written(int $index): void
    {
        if (! isset($this->exports[$index])) {
            return;
        }
        $this->exports[$index]['state'] = self::WRITTEN;
        $newest = null;
        foreach ($this->exports as $i => $export) {
            if ($export['state'] === self::WRITTEN && (is_null($newest) || $export['frame'] > $this->exports[$newest]['frame'])) {
                $newest = $i;
            }
        }
        foreach ($this->exports as $i => $export) {
            if ($export['state'] === self::WRITTEN && $i !== $newest) {
                $this->returned($i);
            }
        }
        if (! $this->released && ! is_null($newest) && ! $this->exports[$newest]['stale']) {
            $this->hand($newest);
        } elseif (! is_null($newest)) {
            $this->returned($newest);
        }
    }

    /** GTK is given a texture over export $index, in place of the one it shows. */
    protected function hand(int $index): void
    {
        $export = $this->exports[$index];
        $this->builder->setWidth($export['size'][0]);
        $this->builder->setHeight($export['size'][1]);
        $this->builder->setFd(0, $export['fd']);
        $this->builder->setStride(0, $export['stride']);
        $this->builder->setOffset(0, $export['offset']);
        $texture = $this->builder->build(fn () => $this->finalized($index));
        if (is_null($texture)) {
            $this->returned($index);

            return;
        }
        $this->exports[$index]['state'] = self::HELD;
        $this->picture->setPaintable($texture);
    }

    /** GTK finalized the texture over export $id: it is free again, or goes when the presenter or its size did. */
    protected function finalized(int $id): void
    {
        if (isset($this->exports[$id])) {
            $this->returned($id);

            return;
        }
        // destroyed while GTK held it: only its descriptor was left open
        if (isset($this->orphans[$id])) {
            posix_close($this->orphans[$id]);
            unset($this->orphans[$id]);
        }
    }

    protected function returned(int $index): void
    {
        if (! isset($this->exports[$index])) {
            return;
        }
        $export = $this->exports[$index];
        if ($this->released || $export['stale']) {
            $this->destroy($index);

            return;
        }
        $this->exports[$index]['state'] = self::FREE;
    }

    /** While an export is being written, GLib's main loop finishes what the GPU has done, so a written frame reaches GTK. */
    protected function watch(): void
    {
        if (! is_null($this->poll)) {
            return;
        }
        $this->poll = g_timeout_add(1, function (): bool {
            if ($this->released) {
                return false;
            }
            $this->device->settle();
            foreach ($this->exports as $export) {
                if ($export['state'] === self::WRITING) {
                    return true;
                }
            }
            $this->poll = null;

            return false;
        });
    }

    /**
     * An export image of $size: linear RGBA8, its memory dedicated and exported as a dmabuf.
     *
     * @param array{int, int} $size
     *
     * @throws VulkanException
     */
    protected function make(array $size): int
    {
        $vk = $this->device->device();
        $external = new VkExternalMemoryImageCreateInfo;
        $external->handleTypes = VK_EXTERNAL_MEMORY_HANDLE_TYPE_DMA_BUF_BIT_EXT;
        $info = new VkImageCreateInfo;
        $info->pNext = $external;
        $info->imageType = VK_IMAGE_TYPE_2D;
        $info->format = VKLogicalDevice::COLOR;
        [$info->extent->width, $info->extent->height, $info->extent->depth] = [$size[0], $size[1], 1];
        $info->mipLevels = 1;
        $info->arrayLayers = 1;
        $info->samples = VK_SAMPLE_COUNT_1_BIT;
        $info->tiling = VK_IMAGE_TILING_LINEAR;
        $info->usage = VK_IMAGE_USAGE_TRANSFER_DST_BIT;
        $info->sharingMode = VK_SHARING_MODE_EXCLUSIVE;
        $info->initialLayout = VK_IMAGE_LAYOUT_UNDEFINED;
        VKLogicalDevice::ok(vkCreateImage($vk, $info, 0, $image), 'vkCreateImage');
        [$memory, $fd] = [null, null];
        try {
            vkGetImageMemoryRequirements($vk, $image, $requirements);
            $dedicated = new VkMemoryDedicatedAllocateInfo;
            $dedicated->image = $image;
            $export = new VkExportMemoryAllocateInfo;
            $export->handleTypes = VK_EXTERNAL_MEMORY_HANDLE_TYPE_DMA_BUF_BIT_EXT;
            $export->pNext = $dedicated;
            $allocate = new VkMemoryAllocateInfo;
            $allocate->pNext = $export;
            $allocate->allocationSize = $requirements->size;
            $allocate->memoryTypeIndex = $this->device->memoryType($requirements->memoryTypeBits, 0, VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT);
            VKLogicalDevice::ok(vkAllocateMemory($vk, $allocate, 0, $memory), 'vkAllocateMemory');
            VKLogicalDevice::ok(vkBindImageMemory($vk, $image, $memory, 0), 'vkBindImageMemory');
            $get = new VkMemoryGetFdInfoKHR;
            $get->memory = $memory;
            $get->handleType = VK_EXTERNAL_MEMORY_HANDLE_TYPE_DMA_BUF_BIT_EXT;
            VKLogicalDevice::ok(vkGetMemoryFdKHR($vk, $get, $fd), 'vkGetMemoryFdKHR');
            $subresource = new VkImageSubresource;
            $subresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
            vkGetImageSubresourceLayout($vk, $image, $subresource, $layout);
        } catch (\Throwable $failure) {
            vkDestroyImage($vk, $image, 0);
            is_null($memory) || vkFreeMemory($vk, $memory, 0);
            is_null($fd) || posix_close($fd);

            throw $failure;
        }
        $index = $this->made++;
        $this->exports[$index] = [
            'id' => $index, 'image' => $image, 'memory' => $memory, 'fd' => $fd, 'stride' => $layout->rowPitch, 'offset' => $layout->offset,
            'size' => $size, 'state' => self::FREE, 'frame' => 0, 'stale' => false,
        ];

        return $index;
    }

    /** Export $index's image and memory go; its descriptor too, unless GTK still holds a texture over it. */
    protected function destroy(int $index): void
    {
        if (! isset($this->exports[$index])) {
            return;
        }
        $export = $this->exports[$index];
        unset($this->exports[$index]);
        $vk = $this->device->device();
        if ($export['state'] === self::WRITING) {
            $this->device->sync();
        }
        vkDestroyImage($vk, $export['image'], 0);
        vkFreeMemory($vk, $export['memory'], 0);
        if ($export['state'] === self::HELD) {
            $this->orphans[$export['id']] = $export['fd'];
        } else {
            posix_close($export['fd']);
        }
    }

    protected static function barrier(VkCommandBuffer $commands, VkImage $image, int $old, int $new, int $srcAccess, int $dstAccess, int $srcStage, int $dstStage, int $from = VK_QUEUE_FAMILY_IGNORED, int $to = VK_QUEUE_FAMILY_IGNORED): void
    {
        $b = new VkImageMemoryBarrier;
        $b->srcAccessMask = $srcAccess;
        $b->dstAccessMask = $dstAccess;
        $b->oldLayout = $old;
        $b->newLayout = $new;
        $b->srcQueueFamilyIndex = $from;
        $b->dstQueueFamilyIndex = $to;
        $b->image = $image;
        $b->subresourceRange->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $b->subresourceRange->levelCount = 1;
        $b->subresourceRange->layerCount = 1;
        vkCmdPipelineBarrier($commands, $srcStage, $dstStage, 0, 0, [], 0, [], 1, [$b]);
    }
}
