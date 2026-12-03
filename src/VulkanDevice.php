<?php

namespace Jovian\Rendering\Vulkan;

use Closure;
use VkQueue;
use VkDevice;
use VkSubmitInfo;
use VkImageCreateInfo;
use VkInstance;
use VkStencilOpState;
use VkPhysicalDevice;
use VkRenderPass;
use VkDescriptorPool;
use VkDescriptorSetLayout;
use VkCommandBuffer;
use VkCommandPool;
use VkPipeline;
use VkFenceCreateInfo;
use VkBufferCreateInfo;
use VkBufferImageCopy;
use VkImageMemoryBarrier;
use VkMemoryAllocateInfo;
use VkSamplerCreateInfo;
use VkAttachmentReference;
use VkSubpassDescription;
use VkSubpassDependency;
use VkImageViewCreateInfo;
use VkAttachmentDescription;
use VkDeviceQueueCreateInfo;
use VkRenderPassCreateInfo;
use VkCommandPoolCreateInfo;
use VkCommandBufferBeginInfo;
use VkShaderModuleCreateInfo;
use VkPhysicalDeviceFeatures2;
use VkDeviceCreateInfo;
use VkPipelineLayoutCreateInfo;
use VkGraphicsPipelineCreateInfo;
use VkCommandBufferAllocateInfo;
use VkDescriptorPoolSize;
use VkDescriptorPoolCreateInfo;
use VkDescriptorSetLayoutBinding;
use VkDescriptorSetLayoutCreateInfo;
use VkPipelineShaderStageCreateInfo;
use VkVertexInputBindingDescription;
use VkVertexInputAttributeDescription;
use VkPipelineDynamicStateCreateInfo;
use VkPipelineViewportStateCreateInfo;
use VkPipelineColorBlendStateCreateInfo;
use VkPipelineMultisampleStateCreateInfo;
use VkPipelineColorBlendAttachmentState;
use VkPipelineVertexInputStateCreateInfo;
use VkPipelineDepthStencilStateCreateInfo;
use VkPipelineInputAssemblyStateCreateInfo;
use VkPipelineRasterizationStateCreateInfo;
use VkPhysicalDeviceHostImageCopyFeatures;
use Surface\Gpu\StencilFace;
use Surface\Gpu\BufferSpec;
use Surface\Gpu\ShaderCode;
use Surface\Gpu\SamplerSpec;
use Surface\Gpu\StencilSpec;
use Surface\Gpu\TextureSpec;
use Surface\Gpu\PipelineSpec;
use Surface\Engines\PixelMemory;
use Surface\Contracts\Gpu\Buffer;
use Surface\Contracts\Gpu\Device;
use Surface\Contracts\Gpu\Shader;
use Surface\Contracts\Gpu\Feature;
use Surface\Contracts\Gpu\Sampler;
use Surface\Contracts\Gpu\Texture;
use Surface\Contracts\Gpu\BufferUse;
use Surface\Contracts\Gpu\Commands;
use Surface\Contracts\Gpu\Pipeline;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Gpu\TextureUse;
use Surface\Contracts\Gpu\ShaderStage;
use Surface\Contracts\Gpu\GpuException;
use Surface\Contracts\Gpu\TextureFormat;

/**
 * A Vulkan device: the first physical device that is not a CPU, its first graphics queue, a command pool, and host
 * image copy where the device offers it. Its stencil format is the packed one the device takes as an attachment,
 * 24-bit depth with stencil when it can and 32-bit when not. Shaders are SPIR-V, bound as SDL's GPU API lays them out:
 * a set for each stage's textures and a set for each stage's uniform blocks.
 */
class VulkanDevice implements Device
{
    /** The Vulkan format DEPTH_STENCIL is on this device. */
    public readonly int $depthStencil;

    public readonly VkQueue $queue;

    public readonly int $family;

    public readonly bool $hostCopy;

    public readonly int $uniformAlignment;

    protected readonly VkCommandPool $pool;

    protected readonly int $colorSamples;

    protected readonly int $stencilSamples;

    /** @var array<string, VkRenderPass> render passes by their shape and load actions */
    protected array $passes = [];

    /** @var list<VkDescriptorPool> descriptor pools a finished batch reset */
    protected array $pools = [];

    public function __construct(
        public readonly VkInstance $instance,
        public readonly VkPhysicalDevice $physical,
        public readonly VkDevice $device,
        int $family,
        bool $hostCopy,
    ) {
        $this->family = $family;
        $this->hostCopy = $hostCopy;
        vkGetDeviceQueue($device, $family, 0, $queue);
        $this->queue = $queue;
        $info = new VkCommandPoolCreateInfo();
        $info->flags = VK_COMMAND_POOL_CREATE_RESET_COMMAND_BUFFER_BIT;
        $info->queueFamilyIndex = $family;
        self::check(vkCreateCommandPool($device, $info, 0, $pool), 'vkCreateCommandPool');
        $this->pool = $pool;
        vkGetPhysicalDeviceFormatProperties($physical, VK_FORMAT_D24_UNORM_S8_UINT, $d24);
        $this->depthStencil = ($d24->optimalTilingFeatures & VK_FORMAT_FEATURE_DEPTH_STENCIL_ATTACHMENT_BIT) !== 0
            ? VK_FORMAT_D24_UNORM_S8_UINT
            : VK_FORMAT_D32_SFLOAT_S8_UINT;
        vkGetPhysicalDeviceProperties($physical, $properties);
        $this->uniformAlignment = max(4, $properties->limits->minUniformBufferOffsetAlignment);
        $this->colorSamples = $properties->limits->framebufferColorSampleCounts;
        $this->stencilSamples = $properties->limits->framebufferStencilSampleCounts;
    }

    /**
     * The device: an instance with portability enumeration, the surface extension and those of the platforms ext-vulkan is built for
     * (Metal on macOS; Xlib and Wayland on Linux) where the loader has them, the
     * first physical device that is not a CPU (else the first), its first graphics queue family, and host image copy
     * and the swapchain where it offers them.
     */
    public static function make(): self
    {
        vkEnumerateInstanceExtensionProperties(null, $count, null);
        vkEnumerateInstanceExtensionProperties(null, $count, $available);
        $offered = array_map(fn (\VkExtensionProperties $e): string => $e->extensionName, $available ?? []);
        $wanted = [VK_KHR_PORTABILITY_ENUMERATION_EXTENSION_NAME, VK_KHR_SURFACE_EXTENSION_NAME];
        foreach (['VK_EXT_METAL_SURFACE_EXTENSION_NAME', 'VK_KHR_XLIB_SURFACE_EXTENSION_NAME', 'VK_KHR_WAYLAND_SURFACE_EXTENSION_NAME'] as $name) {
            if (defined($name)) {
                $wanted[] = constant($name);
            }
        }
        $app = new \VkApplicationInfo();
        $app->apiVersion = VK_API_VERSION_1_4;
        $info = new \VkInstanceCreateInfo();
        $info->pApplicationInfo = $app;
        $info->ppEnabledExtensionNames = array_values(array_intersect($wanted, $offered));
        $info->enabledExtensionCount = count($info->ppEnabledExtensionNames);
        if (in_array(VK_KHR_PORTABILITY_ENUMERATION_EXTENSION_NAME, $offered, true)) {
            $info->flags |= VK_INSTANCE_CREATE_ENUMERATE_PORTABILITY_BIT_KHR;
        }
        self::check(vkCreateInstance($info, 0, $instance), 'vkCreateInstance');

        vkEnumeratePhysicalDevices($instance, $count, null);
        vkEnumeratePhysicalDevices($instance, $count, $devices);
        if (empty($devices)) {
            throw new GpuException('Vulkan finds no physical device.');
        }
        $physical = $devices[0];
        foreach ($devices as $candidate) {
            vkGetPhysicalDeviceProperties($candidate, $properties);
            if ($properties->deviceType !== VK_PHYSICAL_DEVICE_TYPE_CPU) {
                $physical = $candidate;
                break;
            }
        }
        vkGetPhysicalDeviceProperties($physical, $properties);
        vkGetPhysicalDeviceQueueFamilyProperties($physical, $count, null);
        vkGetPhysicalDeviceQueueFamilyProperties($physical, $count, $families);
        $family = null;
        foreach ($families as $index => $candidate) {
            if (($candidate->queueFlags & VK_QUEUE_GRAPHICS_BIT) !== 0) {
                $family = $index;
                break;
            }
        }
        if (is_null($family)) {
            throw new GpuException('The Vulkan device has no graphics queue.');
        }

        vkEnumerateDeviceExtensionProperties($physical, null, $count, null);
        vkEnumerateDeviceExtensionProperties($physical, null, $count, $deviceAvailable);
        $deviceOffered = array_map(fn (\VkExtensionProperties $e): string => $e->extensionName, $deviceAvailable ?? []);
        $queue = new VkDeviceQueueCreateInfo();
        $queue->queueFamilyIndex = $family;
        $queue->queueCount = 1;
        $queue->pQueuePriorities = [1.0];
        $create = new VkDeviceCreateInfo();
        $create->queueCreateInfoCount = 1;
        $create->pQueueCreateInfos = [$queue];
        $create->ppEnabledExtensionNames = array_values(array_intersect([VK_KHR_SWAPCHAIN_EXTENSION_NAME, VK_KHR_PORTABILITY_SUBSET_EXTENSION_NAME], $deviceOffered));
        $create->enabledExtensionCount = count($create->ppEnabledExtensionNames);
        $features = new VkPhysicalDeviceHostImageCopyFeatures();
        $probe = new VkPhysicalDeviceFeatures2();
        $probe->pNext = $features;
        vkGetPhysicalDeviceFeatures2($physical, $probe);
        $hostCopy = $properties->apiVersion >= VK_API_VERSION_1_4 && $features->hostImageCopy;
        if ($hostCopy) {
            $enable = new VkPhysicalDeviceHostImageCopyFeatures();
            $enable->hostImageCopy = true;
            $create->pNext = $enable;
        }
        self::check(vkCreateDevice($physical, $create, 0, $device), 'vkCreateDevice');

        return new self($instance, $physical, $device, $family, $hostCopy);
    }

    /** Compute is a queue capability Vulkan reports for the queue family the device uses. */
    public function supports(Feature $feature): bool
    {
        vkGetPhysicalDeviceQueueFamilyProperties($this->physical, $count, null);
        vkGetPhysicalDeviceQueueFamilyProperties($this->physical, $count, $families);

        return match ($feature) {
            Feature::COMPUTE => ($families[$this->family]->queueFlags & VK_QUEUE_COMPUTE_BIT) !== 0,
        };
    }

    public function renders(TextureFormat $format): bool
    {
        vkGetPhysicalDeviceFormatProperties($this->physical, $this->format($format), $properties);
        $wanted = $format === TextureFormat::DEPTH_STENCIL ? VK_FORMAT_FEATURE_DEPTH_STENCIL_ATTACHMENT_BIT : VK_FORMAT_FEATURE_COLOR_ATTACHMENT_BIT;

        return ($properties->optimalTilingFeatures & $wanted) !== 0;
    }

    /** The most samples an attachment of $format takes, from the device's framebuffer sample counts. */
    public function samples(TextureFormat $format): int
    {
        $counts = $format === TextureFormat::DEPTH_STENCIL ? $this->stencilSamples : $this->colorSamples;
        foreach ([8, 4, 2] as $count) {
            if (($counts & VulkanFormats::samples($count)) !== 0) {
                return $count;
            }
        }

        return 1;
    }

    /** A copy keeps a texture's bytes: a color texture is read in its own byte order. */
    public function reads(TextureFormat $format, FormatSpec $memory): bool
    {
        $orders = match ($format) {
            TextureFormat::RGBA8 => [FormatSpec::rgba8Premultiplied(), FormatSpec::rgba8Straight()],
            TextureFormat::BGRA8 => [FormatSpec::bgra8Premultiplied(), FormatSpec::bgra8Straight()],
            TextureFormat::DEPTH_STENCIL => [],
        };
        foreach ($orders as $order) {
            if ($order->equals($memory)) {
                return true;
            }
        }

        return false;
    }

    public function languages(): array
    {
        return ['spirv'];
    }

    public function texture(TextureSpec $spec): Texture
    {
        $most = $this->samples($spec->format);
        if ($spec->samples > $most) {
            throw GpuException::textureNotMade($spec, "the device takes at most {$most} samples of it.");
        }
        $stencil = $spec->format === TextureFormat::DEPTH_STENCIL;
        $usage = 0;
        if ($spec->uses(TextureUse::TARGET)) {
            $usage |= $stencil ? VK_IMAGE_USAGE_DEPTH_STENCIL_ATTACHMENT_BIT : VK_IMAGE_USAGE_COLOR_ATTACHMENT_BIT;
        }
        if ($spec->uses(TextureUse::SAMPLED)) {
            $usage |= VK_IMAGE_USAGE_SAMPLED_BIT;
        }
        $hostCopy = false;
        if (! $stencil && $spec->samples === 1) {
            $usage |= VK_IMAGE_USAGE_TRANSFER_SRC_BIT | VK_IMAGE_USAGE_TRANSFER_DST_BIT;
            $hostCopy = $this->hostCopy;
            if ($hostCopy) {
                $usage |= VK_IMAGE_USAGE_HOST_TRANSFER_BIT;
            }
        }
        $format = $this->format($spec->format);
        $info = new VkImageCreateInfo();
        $info->imageType = VK_IMAGE_TYPE_2D;
        $info->format = $format;
        $info->extent->width = $spec->width;
        $info->extent->height = $spec->height;
        $info->extent->depth = 1;
        $info->mipLevels = 1;
        $info->arrayLayers = 1;
        $info->samples = VulkanFormats::samples($spec->samples);
        $info->tiling = VK_IMAGE_TILING_OPTIMAL;
        $info->usage = $usage;
        $info->sharingMode = VK_SHARING_MODE_EXCLUSIVE;
        $info->initialLayout = VK_IMAGE_LAYOUT_UNDEFINED;
        if (vkCreateImage($this->device, $info, 0, $image) !== VK_SUCCESS) {
            throw GpuException::textureNotMade($spec, 'Vulkan made no image.');
        }
        vkGetImageMemoryRequirements($this->device, $image, $requirements);
        $memory = $this->allocate($requirements->size, $requirements->memoryTypeBits, VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT);
        self::check(vkBindImageMemory($this->device, $image, $memory, 0), 'vkBindImageMemory');
        $view = new VkImageViewCreateInfo();
        $view->image = $image;
        $view->viewType = VK_IMAGE_VIEW_TYPE_2D;
        $view->format = $format;
        $view->subresourceRange->aspectMask = $this->aspect($spec->format);
        $view->subresourceRange->levelCount = 1;
        $view->subresourceRange->layerCount = 1;
        self::check(vkCreateImageView($this->device, $view, 0, $imageView), 'vkCreateImageView');
        $this->once(function (VkCommandBuffer $commands) use ($image, $spec): void {
            $this->general($commands, $image, $this->aspect($spec->format), VK_IMAGE_LAYOUT_UNDEFINED);
        });

        return new VulkanTexture($this, $image, $memory, $imageView, $spec->width, $spec->height, $spec->format, $format, $spec->samples, $hostCopy);
    }

    public function buffer(BufferSpec $spec): Buffer
    {
        $usage = VK_BUFFER_USAGE_TRANSFER_DST_BIT | match ($spec->use) {
            BufferUse::VERTEX => VK_BUFFER_USAGE_VERTEX_BUFFER_BIT,
            BufferUse::INDEX => VK_BUFFER_USAGE_INDEX_BUFFER_BIT,
        };
        [$buffer, $memory] = $this->rawBuffer($spec->length, $usage, VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT);

        return new VulkanBuffer($this, $buffer, $memory, $spec->length);
    }

    public function sampler(SamplerSpec $spec): Sampler
    {
        $info = new VkSamplerCreateInfo();
        $info->minFilter = VulkanFormats::filter($spec->shrunk);
        $info->magFilter = VulkanFormats::filter($spec->enlarged);
        $info->mipmapMode = VK_SAMPLER_MIPMAP_MODE_NEAREST;
        $info->addressModeU = VulkanFormats::address($spec->across);
        $info->addressModeV = VulkanFormats::address($spec->down);
        $info->addressModeW = VulkanFormats::address($spec->down);
        $info->maxAnisotropy = 1.0;
        $info->borderColor = VK_BORDER_COLOR_FLOAT_TRANSPARENT_BLACK;
        self::check(vkCreateSampler($this->device, $info, 0, $sampler), 'vkCreateSampler');

        return new VulkanSampler($this, $sampler);
    }

    public function shader(ShaderCode $code): Shader
    {
        $source = $code->sources['spirv'] ?? throw GpuException::noLanguage($code->languages(), $this->languages());
        $info = new VkShaderModuleCreateInfo();
        $info->pCode = $source->code;
        $info->codeSize = strlen($source->code);
        $result = vkCreateShaderModule($this->device, $info, 0, $module);
        if ($result !== VK_SUCCESS) {
            throw GpuException::shaderRefused("vkCreateShaderModule answered {$result}.");
        }

        return new VulkanShader($this, $module, $source->entryPoint, $code);
    }

    public function pipeline(PipelineSpec $spec): Pipeline
    {
        $this->mine($spec->vertex);
        $this->mine($spec->fragment);
        /** @var VulkanShader $vertex */
        $vertex = $spec->vertex;
        /** @var VulkanShader $fragment */
        $fragment = $spec->fragment;
        $sets = [
            $this->setLayout(VK_DESCRIPTOR_TYPE_COMBINED_IMAGE_SAMPLER, $vertex->code->textureSlots, VK_SHADER_STAGE_VERTEX_BIT),
            $this->setLayout(VK_DESCRIPTOR_TYPE_UNIFORM_BUFFER, $vertex->code->uniformSlots, VK_SHADER_STAGE_VERTEX_BIT),
            $this->setLayout(VK_DESCRIPTOR_TYPE_COMBINED_IMAGE_SAMPLER, $fragment->code->textureSlots, VK_SHADER_STAGE_FRAGMENT_BIT),
            $this->setLayout(VK_DESCRIPTOR_TYPE_UNIFORM_BUFFER, $fragment->code->uniformSlots, VK_SHADER_STAGE_FRAGMENT_BIT),
        ];
        $info = new VkPipelineLayoutCreateInfo();
        $info->setLayoutCount = 4;
        $info->pSetLayouts = $sets;
        self::check(vkCreatePipelineLayout($this->device, $info, 0, $layout), 'vkCreatePipelineLayout');
        $pipeline = new VulkanPipeline($this, $spec, $layout, $sets, $this->made($spec, $layout, false));

        return $pipeline;
    }

    /** The Vulkan pipeline of $pipeline for a pass that resolves or does not. */
    public function graphics(VulkanPipeline $pipeline, bool $resolves): VkPipeline
    {
        return $this->made($pipeline->spec, $pipeline->layout, $resolves);
    }

    public function commands(): Commands
    {
        return new VulkanCommands($this, $this->begin());
    }

    public function read(Texture $texture, FormatSpec $format): PixelMemory
    {
        $this->mine($texture);
        /** @var VulkanTexture $texture */
        if (! $this->reads($texture->format(), $format)) {
            throw GpuException::formatNotRead($texture->format(), $format);
        }
        if ($texture->samples > 1) {
            throw new GpuException("A texture of {$texture->samples} samples is not read; resolve it into one that is.");
        }
        [$width, $height] = $texture->size();
        [$buffer, $memory] = $this->rawBuffer($width * $height * 4, VK_BUFFER_USAGE_TRANSFER_DST_BIT, VK_MEMORY_PROPERTY_HOST_VISIBLE_BIT | VK_MEMORY_PROPERTY_HOST_COHERENT_BIT);
        $this->once(function (VkCommandBuffer $commands) use ($texture, $buffer, $width, $height): void {
            $this->barrier($commands);
            $region = new VkBufferImageCopy();
            $region->bufferRowLength = $width;
            $region->bufferImageHeight = $height;
            $region->imageSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
            $region->imageSubresource->layerCount = 1;
            $region->imageExtent->width = $width;
            $region->imageExtent->height = $height;
            $region->imageExtent->depth = 1;
            vkCmdCopyImageToBuffer($commands, $texture->image, VK_IMAGE_LAYOUT_GENERAL, $buffer, 1, [$region]);
        });
        $owner = new VulkanDownload($this, $buffer, $memory);
        self::check(vkMapMemory($this->device, $memory, 0, $width * $height * 4, 0, $address), 'vkMapMemory');

        return new PixelMemory($address, $width, $height, $width * 4, $format, $owner);
    }

    /**
     * Refuses a texture, buffer, sampler, shader or pipeline another device made.
     *
     * @throws GpuException When $handle is not this device's.
     */
    public function mine(object $handle): void
    {
        $ours = ($handle instanceof VulkanTexture || $handle instanceof VulkanBuffer || $handle instanceof VulkanSampler
            || $handle instanceof VulkanShader || $handle instanceof VulkanPipeline) && $handle->device === $this;
        if (! $ours) {
            throw GpuException::anotherDevice();
        }
    }

    /** The Vulkan format of $format on this device. */
    public function format(TextureFormat $format): int
    {
        return $format === TextureFormat::DEPTH_STENCIL ? $this->depthStencil : VulkanFormats::color($format);
    }

    public function aspect(TextureFormat $format): int
    {
        return $format === TextureFormat::DEPTH_STENCIL ? VK_IMAGE_ASPECT_DEPTH_BIT | VK_IMAGE_ASPECT_STENCIL_BIT : VK_IMAGE_ASPECT_COLOR_BIT;
    }

    public function pool(): VkCommandPool
    {
        return $this->pool;
    }

    /** A command buffer begun for one submit. */
    public function begin(): VkCommandBuffer
    {
        $allocate = new VkCommandBufferAllocateInfo();
        $allocate->commandPool = $this->pool;
        $allocate->level = VK_COMMAND_BUFFER_LEVEL_PRIMARY;
        $allocate->commandBufferCount = 1;
        self::check(vkAllocateCommandBuffers($this->device, $allocate, $buffers), 'vkAllocateCommandBuffers');
        $begin = new VkCommandBufferBeginInfo();
        $begin->flags = VK_COMMAND_BUFFER_USAGE_ONE_TIME_SUBMIT_BIT;
        self::check(vkBeginCommandBuffer($buffers[0], $begin), 'vkBeginCommandBuffer');

        return $buffers[0];
    }

    /** Ends a command buffer, submits it, waits for the card to finish it and frees it. */
    public function finish(VkCommandBuffer $commands): void
    {
        self::check(vkEndCommandBuffer($commands), 'vkEndCommandBuffer');
        self::check(vkCreateFence($this->device, new VkFenceCreateInfo(), 0, $fence), 'vkCreateFence');
        $submit = new VkSubmitInfo();
        $submit->commandBufferCount = 1;
        $submit->pCommandBuffers = [$commands];
        try {
            self::check(vkQueueSubmit($this->queue, 1, [$submit], $fence), 'vkQueueSubmit');
            self::check(vkWaitForFences($this->device, 1, [$fence], true, PHP_INT_MAX), 'vkWaitForFences');
        } finally {
            vkDestroyFence($this->device, $fence, 0);
            vkFreeCommandBuffers($this->device, $this->pool, 1, [$commands]);
        }
    }

    /** Records with $record into a command buffer of its own, then submits it and waits. */
    public function once(Closure $record): void
    {
        $commands = $this->begin();
        $record($commands);
        $this->finish($commands);
    }

    /** One barrier between everything recorded before it and everything after: the passes of a batch run in order. */
    public function barrier(VkCommandBuffer $commands): void
    {
        $barrier = new \VkMemoryBarrier();
        $barrier->srcAccessMask = VK_ACCESS_MEMORY_WRITE_BIT;
        $barrier->dstAccessMask = VK_ACCESS_MEMORY_READ_BIT | VK_ACCESS_MEMORY_WRITE_BIT;
        vkCmdPipelineBarrier($commands, VK_PIPELINE_STAGE_ALL_COMMANDS_BIT, VK_PIPELINE_STAGE_ALL_COMMANDS_BIT, 0, 1, [$barrier], 0, [], 0, []);
    }

    /** A render pass of this shape and these load actions, made once; every attachment is GENERAL before and after. */
    public function renderPass(int $format, int $samples, bool $stencil, bool $resolves, int $load, int $stencilLoad): VkRenderPass
    {
        $key = implode(':', [$format, $samples, (int) $stencil, (int) $resolves, $load, $stencilLoad]);
        if (isset($this->passes[$key])) {
            return $this->passes[$key];
        }
        $attachments = [];
        $color = new VkAttachmentDescription();
        $color->format = $format;
        $color->samples = VulkanFormats::samples($samples);
        $color->loadOp = $load;
        $color->storeOp = $resolves ? VK_ATTACHMENT_STORE_OP_DONT_CARE : VK_ATTACHMENT_STORE_OP_STORE;
        $color->stencilLoadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
        $color->stencilStoreOp = VK_ATTACHMENT_STORE_OP_DONT_CARE;
        $color->initialLayout = $load === VK_ATTACHMENT_LOAD_OP_LOAD ? VK_IMAGE_LAYOUT_GENERAL : VK_IMAGE_LAYOUT_UNDEFINED;
        $color->finalLayout = VK_IMAGE_LAYOUT_GENERAL;
        $attachments[] = $color;
        $colorReference = new VkAttachmentReference();
        $colorReference->attachment = 0;
        $colorReference->layout = VK_IMAGE_LAYOUT_COLOR_ATTACHMENT_OPTIMAL;
        $subpass = new VkSubpassDescription();
        $subpass->pipelineBindPoint = VK_PIPELINE_BIND_POINT_GRAPHICS;
        $subpass->colorAttachmentCount = 1;
        $subpass->pColorAttachments = [$colorReference];
        if ($resolves) {
            $resolve = new VkAttachmentDescription();
            $resolve->format = $format;
            $resolve->samples = VK_SAMPLE_COUNT_1_BIT;
            $resolve->loadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
            $resolve->storeOp = VK_ATTACHMENT_STORE_OP_STORE;
            $resolve->stencilLoadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
            $resolve->stencilStoreOp = VK_ATTACHMENT_STORE_OP_DONT_CARE;
            $resolve->initialLayout = VK_IMAGE_LAYOUT_UNDEFINED;
            $resolve->finalLayout = VK_IMAGE_LAYOUT_GENERAL;
            $attachments[] = $resolve;
            $resolveReference = new VkAttachmentReference();
            $resolveReference->attachment = 1;
            $resolveReference->layout = VK_IMAGE_LAYOUT_COLOR_ATTACHMENT_OPTIMAL;
            $subpass->pResolveAttachments = [$resolveReference];
        }
        if ($stencil) {
            $depth = new VkAttachmentDescription();
            $depth->format = $this->depthStencil;
            $depth->samples = VulkanFormats::samples($samples);
            $depth->loadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
            $depth->storeOp = VK_ATTACHMENT_STORE_OP_DONT_CARE;
            $depth->stencilLoadOp = $stencilLoad;
            $depth->stencilStoreOp = VK_ATTACHMENT_STORE_OP_STORE;
            $depth->initialLayout = $stencilLoad === VK_ATTACHMENT_LOAD_OP_LOAD ? VK_IMAGE_LAYOUT_GENERAL : VK_IMAGE_LAYOUT_UNDEFINED;
            $depth->finalLayout = VK_IMAGE_LAYOUT_GENERAL;
            $depthReference = new VkAttachmentReference();
            $depthReference->attachment = count($attachments);
            $depthReference->layout = VK_IMAGE_LAYOUT_DEPTH_STENCIL_ATTACHMENT_OPTIMAL;
            $attachments[] = $depth;
            $subpass->pDepthStencilAttachment = $depthReference;
        }
        $before = new VkSubpassDependency();
        $before->srcSubpass = VK_SUBPASS_EXTERNAL;
        $before->dstSubpass = 0;
        $before->srcStageMask = VK_PIPELINE_STAGE_ALL_COMMANDS_BIT;
        $before->dstStageMask = VK_PIPELINE_STAGE_ALL_COMMANDS_BIT;
        $before->srcAccessMask = VK_ACCESS_MEMORY_WRITE_BIT;
        $before->dstAccessMask = VK_ACCESS_MEMORY_READ_BIT | VK_ACCESS_MEMORY_WRITE_BIT;
        $after = new VkSubpassDependency();
        $after->srcSubpass = 0;
        $after->dstSubpass = VK_SUBPASS_EXTERNAL;
        $after->srcStageMask = VK_PIPELINE_STAGE_ALL_COMMANDS_BIT;
        $after->dstStageMask = VK_PIPELINE_STAGE_ALL_COMMANDS_BIT;
        $after->srcAccessMask = VK_ACCESS_MEMORY_WRITE_BIT;
        $after->dstAccessMask = VK_ACCESS_MEMORY_READ_BIT | VK_ACCESS_MEMORY_WRITE_BIT;
        $info = new VkRenderPassCreateInfo();
        $info->attachmentCount = count($attachments);
        $info->pAttachments = $attachments;
        $info->subpassCount = 1;
        $info->pSubpasses = [$subpass];
        $info->dependencyCount = 2;
        $info->pDependencies = [$before, $after];
        self::check(vkCreateRenderPass($this->device, $info, 0, $pass), 'vkCreateRenderPass');

        return $this->passes[$key] = $pass;
    }

    /** A descriptor pool for one batch: a pool a finished batch reset, or a new one. */
    public function descriptorPool(): VkDescriptorPool
    {
        if ($this->pools !== []) {
            return array_pop($this->pools);
        }
        $samplers = new VkDescriptorPoolSize();
        $samplers->type = VK_DESCRIPTOR_TYPE_COMBINED_IMAGE_SAMPLER;
        $samplers->descriptorCount = 1024;
        $uniforms = new VkDescriptorPoolSize();
        $uniforms->type = VK_DESCRIPTOR_TYPE_UNIFORM_BUFFER;
        $uniforms->descriptorCount = 1024;
        $info = new VkDescriptorPoolCreateInfo();
        $info->maxSets = 1024;
        $info->poolSizeCount = 2;
        $info->pPoolSizes = [$samplers, $uniforms];
        self::check(vkCreateDescriptorPool($this->device, $info, 0, $pool), 'vkCreateDescriptorPool');

        return $pool;
    }

    /** Takes back a batch's descriptor pool once the batch is done, reset. */
    public function returnPool(VkDescriptorPool $pool): void
    {
        self::check(vkResetDescriptorPool($this->device, $pool, 0), 'vkResetDescriptorPool');
        $this->pools[] = $pool;
    }

    /**
     * A buffer of $size bytes in memory with $properties, bound.
     *
     * @return array{\VkBuffer, \VkDeviceMemory}
     */
    public function rawBuffer(int $size, int $usage, int $properties): array
    {
        $info = new VkBufferCreateInfo();
        $info->size = $size;
        $info->usage = $usage;
        $info->sharingMode = VK_SHARING_MODE_EXCLUSIVE;
        self::check(vkCreateBuffer($this->device, $info, 0, $buffer), 'vkCreateBuffer');
        vkGetBufferMemoryRequirements($this->device, $buffer, $requirements);
        $memory = $this->allocate($requirements->size, $requirements->memoryTypeBits, $properties);
        self::check(vkBindBufferMemory($this->device, $buffer, $memory, 0), 'vkBindBufferMemory');

        return [$buffer, $memory];
    }

    /** @throws GpuException When a Vulkan call did not answer VK_SUCCESS. */
    public static function check(int $result, string $call): void
    {
        if ($result !== VK_SUCCESS) {
            throw new GpuException("{$call}() answered {$result}.");
        }
    }

    /** Moves an image from $from into the GENERAL layout it is kept in. */
    protected function general(VkCommandBuffer $commands, \VkImage $image, int $aspect, int $from): void
    {
        $barrier = new VkImageMemoryBarrier();
        $barrier->srcAccessMask = 0;
        $barrier->dstAccessMask = VK_ACCESS_MEMORY_READ_BIT | VK_ACCESS_MEMORY_WRITE_BIT;
        $barrier->oldLayout = $from;
        $barrier->newLayout = VK_IMAGE_LAYOUT_GENERAL;
        $barrier->srcQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $barrier->dstQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $barrier->image = $image;
        $barrier->subresourceRange->aspectMask = $aspect;
        $barrier->subresourceRange->levelCount = 1;
        $barrier->subresourceRange->layerCount = 1;
        vkCmdPipelineBarrier($commands, VK_PIPELINE_STAGE_ALL_COMMANDS_BIT, VK_PIPELINE_STAGE_ALL_COMMANDS_BIT, 0, 0, [], 0, [], 1, [$barrier]);
    }

    protected function allocate(int $size, int $types, int $properties): \VkDeviceMemory
    {
        vkGetPhysicalDeviceMemoryProperties($this->physical, $memory);
        foreach ($memory->memoryTypes as $index => $type) {
            if ($index < $memory->memoryTypeCount && ($types & (1 << $index)) !== 0 && ($type->propertyFlags & $properties) === $properties) {
                $info = new VkMemoryAllocateInfo();
                $info->allocationSize = $size;
                $info->memoryTypeIndex = $index;
                self::check(vkAllocateMemory($this->device, $info, 0, $allocated), 'vkAllocateMemory');

                return $allocated;
            }
        }

        throw new GpuException('Vulkan has no memory type for the allocation.');
    }

    protected function setLayout(int $type, int $count, int $stage): VkDescriptorSetLayout
    {
        $bindings = [];
        for ($slot = 0; $slot < $count; $slot++) {
            $binding = new VkDescriptorSetLayoutBinding();
            $binding->binding = $slot;
            $binding->descriptorType = $type;
            $binding->descriptorCount = 1;
            $binding->stageFlags = $stage;
            $bindings[] = $binding;
        }
        $info = new VkDescriptorSetLayoutCreateInfo();
        $info->bindingCount = $count;
        $info->pBindings = $bindings;
        self::check(vkCreateDescriptorSetLayout($this->device, $info, 0, $layout), 'vkCreateDescriptorSetLayout');

        return $layout;
    }

    /**
     * The Vulkan pipeline of $spec for a pass that resolves or does not: no culling, the front face counter-clockwise
     * as seen on the target with its first row at the top (the viewport is of negative height), the viewport, scissor
     * and stencil reference set by the pass.
     */
    protected function made(PipelineSpec $spec, \VkPipelineLayout $layout, bool $resolves): VkPipeline
    {
        /** @var VulkanShader $vertex */
        $vertex = $spec->vertex;
        /** @var VulkanShader $fragment */
        $fragment = $spec->fragment;
        $stages = [];
        foreach ([[$vertex, VK_SHADER_STAGE_VERTEX_BIT], [$fragment, VK_SHADER_STAGE_FRAGMENT_BIT]] as [$shader, $bit]) {
            $stage = new VkPipelineShaderStageCreateInfo();
            $stage->stage = $bit;
            $stage->module = $shader->module;
            $stage->pName = $shader->entryPoint;
            $stages[] = $stage;
        }
        $bindings = [];
        foreach ($spec->layout->buffers as $slot => $buffer) {
            $binding = new VkVertexInputBindingDescription();
            $binding->binding = $slot;
            $binding->stride = $buffer->stride;
            $binding->inputRate = VulkanFormats::rate($buffer->rate);
            $bindings[] = $binding;
        }
        $attributes = [];
        foreach ($spec->layout->attributes as $attribute) {
            $entry = new VkVertexInputAttributeDescription();
            $entry->location = $attribute->location;
            $entry->binding = $attribute->buffer;
            $entry->format = VulkanFormats::vertex($attribute->format);
            $entry->offset = $attribute->offset;
            $attributes[] = $entry;
        }
        $input = new VkPipelineVertexInputStateCreateInfo();
        $input->vertexBindingDescriptionCount = count($bindings);
        $input->pVertexBindingDescriptions = $bindings;
        $input->vertexAttributeDescriptionCount = count($attributes);
        $input->pVertexAttributeDescriptions = $attributes;
        $assembly = new VkPipelineInputAssemblyStateCreateInfo();
        $assembly->topology = VulkanFormats::primitive($spec->primitive);
        $viewport = new VkPipelineViewportStateCreateInfo();
        $viewport->viewportCount = 1;
        $viewport->scissorCount = 1;
        $raster = new VkPipelineRasterizationStateCreateInfo();
        $raster->polygonMode = VK_POLYGON_MODE_FILL;
        $raster->cullMode = VK_CULL_MODE_NONE;
        $raster->frontFace = VK_FRONT_FACE_COUNTER_CLOCKWISE;
        $raster->lineWidth = 1.0;
        $multisample = new VkPipelineMultisampleStateCreateInfo();
        $multisample->rasterizationSamples = VulkanFormats::samples($spec->samples);
        $depthStencil = new VkPipelineDepthStencilStateCreateInfo();
        $depthStencil->depthCompareOp = VK_COMPARE_OP_ALWAYS;
        if (! is_null($spec->stencil)) {
            $depthStencil->stencilTestEnable = true;
            $depthStencil->front = $this->face($spec->stencil, $spec->stencil->front);
            $depthStencil->back = $this->face($spec->stencil, $spec->stencil->back);
        }
        $attachment = new VkPipelineColorBlendAttachmentState();
        $attachment->colorWriteMask = $spec->writesColor
            ? VK_COLOR_COMPONENT_R_BIT | VK_COLOR_COMPONENT_G_BIT | VK_COLOR_COMPONENT_B_BIT | VK_COLOR_COMPONENT_A_BIT
            : 0;
        if (! is_null($spec->blend)) {
            $attachment->blendEnable = true;
            $attachment->srcColorBlendFactor = VulkanFormats::blendFactor($spec->blend->colorSource);
            $attachment->dstColorBlendFactor = VulkanFormats::blendFactor($spec->blend->colorDestination);
            $attachment->srcAlphaBlendFactor = VulkanFormats::blendFactor($spec->blend->alphaSource);
            $attachment->dstAlphaBlendFactor = VulkanFormats::blendFactor($spec->blend->alphaDestination);
            $attachment->colorBlendOp = VulkanFormats::blendOperation($spec->blend->operation);
            $attachment->alphaBlendOp = VulkanFormats::blendOperation($spec->blend->operation);
        }
        $blend = new VkPipelineColorBlendStateCreateInfo();
        $blend->attachmentCount = 1;
        $blend->pAttachments = [$attachment];
        $dynamic = new VkPipelineDynamicStateCreateInfo();
        $dynamic->pDynamicStates = [VK_DYNAMIC_STATE_VIEWPORT, VK_DYNAMIC_STATE_SCISSOR, VK_DYNAMIC_STATE_STENCIL_REFERENCE];
        $dynamic->dynamicStateCount = 3;
        $info = new VkGraphicsPipelineCreateInfo();
        $info->stageCount = 2;
        $info->pStages = $stages;
        $info->pVertexInputState = $input;
        $info->pInputAssemblyState = $assembly;
        $info->pViewportState = $viewport;
        $info->pRasterizationState = $raster;
        $info->pMultisampleState = $multisample;
        $info->pDepthStencilState = $depthStencil;
        $info->pColorBlendState = $blend;
        $info->pDynamicState = $dynamic;
        $info->layout = $layout;
        $info->renderPass = $this->renderPass(VulkanFormats::color($spec->format), $spec->samples, ! is_null($spec->stencil), $resolves, VK_ATTACHMENT_LOAD_OP_CLEAR, VK_ATTACHMENT_LOAD_OP_CLEAR);
        $info->subpass = 0;
        $result = vkCreateGraphicsPipelines($this->device, 0, 1, [$info], 0, $pipelines);
        if ($result !== VK_SUCCESS) {
            throw GpuException::pipelineRefused("vkCreateGraphicsPipelines answered {$result}.");
        }

        return $pipelines[0];
    }

    protected function face(StencilSpec $spec, StencilFace $face): VkStencilOpState
    {
        $state = new VkStencilOpState();
        $state->compareOp = VulkanFormats::compare($spec->compare);
        $state->failOp = VulkanFormats::stencil($face->fail);
        $state->depthFailOp = VulkanFormats::stencil($face->depthFail);
        $state->passOp = VulkanFormats::stencil($face->pass);
        $state->compareMask = $spec->readMask;
        $state->writeMask = $spec->writeMask;

        return $state;
    }
}
