<?php

namespace Jovian\Rendering\Vulkan\Engine;

use Surface\Contracts\Engines\EngineException;
use VkApplicationInfo;
use VkCommandPool;
use VkCommandPoolCreateInfo;
use VkDevice;
use VkDeviceCreateInfo;
use VkDeviceMemory;
use VkDeviceQueueCreateInfo;
use VkExtensionProperties;
use VkImage;
use VkImageCreateInfo;
use VkImageView;
use VkImageViewCreateInfo;
use VkInstance;
use VkInstanceCreateInfo;
use VkMemoryAllocateInfo;
use VkPhysicalDevice;
use VkQueue;
use WeakMap;

/**
 * One instance, one graphics card, one queue that takes graphics commands, and what every frame shares: the
 * command pool and the render pass. The software device (VK_PHYSICAL_DEVICE_TYPE_CPU) is refused by name.
 */
final class VulkanDevice
{
    public readonly VkInstance $instance;

    public readonly VkPhysicalDevice $physical;

    public readonly VkDevice $device;

    public readonly VkQueue $queue;

    public readonly int $family;

    /** The card's name, as Vulkan gives it. */
    public readonly string $name;

    /** The longest side an image of this card can have. */
    public readonly int $largestSide;

    public readonly VkCommandPool $pool;

    public readonly VulkanRenderPass $pass;

    /** @var WeakMap<object, true> what was made on this device and is still held, each with release() */
    private WeakMap $made;

    /** @throws EngineException */
    public function __construct(?string $named = null, int $samples = 4)
    {
        $this->made = new WeakMap();
        $this->instance = self::instance();
        try {
            [$physicals, $listed] = self::listed($this->instance);
            $chosen = self::choose($listed, $named);
        } catch (EngineException $refused) {
            vkDestroyInstance($this->instance, 0);

            throw $refused;
        }
        $this->physical = $physicals[$chosen];
        $this->name = $listed[$chosen]['name'];
        $this->family = $listed[$chosen]['family'];

        vkGetPhysicalDeviceProperties($this->physical, $properties);
        $limits = $properties->limits;
        $this->largestSide = min($limits->maxImageDimension2D, $limits->maxFramebufferWidth, $limits->maxFramebufferHeight);

        $this->device = $this->logical();
        vkGetDeviceQueue($this->device, $this->family, 0, $queue);
        $this->queue = $queue;

        $info = new VkCommandPoolCreateInfo();
        $info->flags = VK_COMMAND_POOL_CREATE_RESET_COMMAND_BUFFER_BIT;
        $info->queueFamilyIndex = $this->family;
        self::ok(vkCreateCommandPool($this->device, $info, 0, $pool), 'vkCreateCommandPool');
        $this->pool = $pool;

        $this->pass = new VulkanRenderPass(
            $this->device,
            self::samples($samples, $limits->framebufferColorSampleCounts & $limits->framebufferStencilSampleCounts),
            $this->stencilFormat(),
        );
    }

    /**
     * Which of $listed the engine draws on: the one named, or the first graphics card that takes graphics.
     *
     * @param list<array{name: string, type: int, family: ?int}> $listed each device's name, VkPhysicalDeviceType
     *                                                                  and first graphics queue family
     *
     * @return int its place in $listed
     *
     * @throws EngineException
     */
    public static function choose(array $listed, ?string $named): int
    {
        $names = implode(', ', array_column($listed, 'name')) ?: 'nothing';
        $software = [];
        foreach ($listed as $at => $device) {
            $cpu = $device['type'] === VK_PHYSICAL_DEVICE_TYPE_CPU;
            if (! is_null($named)) {
                if ($device['name'] !== $named) {
                    continue;
                }
                $cpu && throw new EngineException("[vulkan] {$named} is Vulkan's software device; the vulkan engine draws on a graphics card only.");
                is_null($device['family']) && throw new EngineException("[vulkan] {$named} has no queue that takes graphics commands.");

                return $at;
            }
            if ($cpu) {
                $software[] = $device['name'];
            } elseif (! is_null($device['family'])) {
                return $at;
            }
        }
        if (! is_null($named)) {
            throw new EngineException("[vulkan] Vulkan lists no device named {$named}. It lists: {$names}.");
        }
        $refused = $software === [] ? '' : ' The vulkan engine refuses the software device '.implode(', ', $software).'.';

        throw new EngineException("[vulkan] Vulkan lists no graphics card with a graphics queue. It lists: {$names}.{$refused}");
    }

    /**
     * Something made on this device, released before the device is destroyed: it has release(), which may be
     * called more than once.
     *
     * @internal
     */
    public function made(object $thing): void
    {
        $this->made[$thing] = true;
    }

    /**
     * A 2D image of its own memory, device local where the card has it.
     *
     * @internal
     *
     * @return array{VkImage, VkDeviceMemory}
     *
     * @throws EngineException
     */
    public function image(int $width, int $height, int $format, int $samples, int $usage): array
    {
        $info = new VkImageCreateInfo();
        $info->imageType = VK_IMAGE_TYPE_2D;
        $info->format = $format;
        $info->extent->width = $width;
        $info->extent->height = $height;
        $info->extent->depth = 1;
        $info->mipLevels = 1;
        $info->arrayLayers = 1;
        $info->samples = $samples;
        $info->tiling = VK_IMAGE_TILING_OPTIMAL;
        $info->usage = $usage;
        $info->sharingMode = VK_SHARING_MODE_EXCLUSIVE;
        $info->initialLayout = VK_IMAGE_LAYOUT_UNDEFINED;
        self::ok(vkCreateImage($this->device, $info, 0, $image), 'vkCreateImage');
        vkGetImageMemoryRequirements($this->device, $image, $requirements);
        $memory = $this->allocate($requirements->size, $requirements->memoryTypeBits, [VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT, 0]);
        self::ok(vkBindImageMemory($this->device, $image, $memory, 0), 'vkBindImageMemory');

        return [$image, $memory];
    }

    /**
     * @internal
     *
     * @throws EngineException
     */
    public function view(VkImage $image, int $format, int $aspect): VkImageView
    {
        $info = new VkImageViewCreateInfo();
        $info->image = $image;
        $info->viewType = VK_IMAGE_VIEW_TYPE_2D;
        $info->format = $format;
        $info->subresourceRange->aspectMask = $aspect;
        $info->subresourceRange->levelCount = 1;
        $info->subresourceRange->layerCount = 1;
        self::ok(vkCreateImageView($this->device, $info, 0, $view), 'vkCreateImageView');

        return $view;
    }

    /**
     * Memory of a type in $typeBits with all the properties of the first of $wanted that the card has.
     *
     * @internal
     *
     * @param list<int> $wanted VkMemoryPropertyFlags, best first
     *
     * @throws EngineException
     */
    public function allocate(int $size, int $typeBits, array $wanted): VkDeviceMemory
    {
        vkGetPhysicalDeviceMemoryProperties($this->physical, $memory);
        $types = array_slice($memory->memoryTypes, 0, $memory->memoryTypeCount);
        foreach ($wanted as $flags) {
            foreach ($types as $index => $type) {
                if (($typeBits & (1 << $index)) === 0 || ($type->propertyFlags & $flags) !== $flags) {
                    continue;
                }
                $info = new VkMemoryAllocateInfo();
                $info->allocationSize = $size;
                $info->memoryTypeIndex = $index;
                self::ok(vkAllocateMemory($this->device, $info, 0, $allocated), 'vkAllocateMemory');

                return $allocated;
            }
        }

        throw new EngineException("[vulkan] {$this->name} has no memory of the type asked for.");
    }

    public function __destruct()
    {
        vkDeviceWaitIdle($this->device);
        // At the end of a script PHP may destroy the device before what was made on it.
        $made = [];
        foreach ($this->made as $thing => $_) {
            $made[] = $thing;
        }
        foreach ($made as $thing) {
            $thing->release();
        }
        $this->pass->release($this->device);
        vkDestroyCommandPool($this->device, $this->pool, 0);
        vkDestroyDevice($this->device, 0);
        vkDestroyInstance($this->instance, 0);
    }

    /**
     * @internal
     *
     * @throws EngineException When Vulkan refused the call.
     */
    public static function ok(int $result, string $call): void
    {
        $result === VK_SUCCESS || throw new EngineException("[vulkan] {$call} refused (VkResult {$result}).");
    }

    /** The highest count of samples at or under $asked that is in $has; 1 where there is none. */
    private static function samples(int $asked, int $has): int
    {
        foreach ([64, 32, 16, 8, 4, 2] as $count) {
            if ($count <= $asked && ($has & $count) !== 0) {
                return $count;
            }
        }

        return 1;
    }

    /** @throws EngineException */
    private function stencilFormat(): int
    {
        foreach ([VK_FORMAT_S8_UINT, VK_FORMAT_D24_UNORM_S8_UINT, VK_FORMAT_D32_SFLOAT_S8_UINT] as $format) {
            vkGetPhysicalDeviceFormatProperties($this->physical, $format, $properties);
            if (($properties->optimalTilingFeatures & VK_FORMAT_FEATURE_DEPTH_STENCIL_ATTACHMENT_BIT) !== 0) {
                return $format;
            }
        }

        throw new EngineException("[vulkan] {$this->name} has no stencil attachment format.");
    }

    /**
     * An instance with no surface extension: the engine opens no window. MoltenVK is a portability driver,
     * listed only when asked for.
     *
     * @throws EngineException
     */
    private static function instance(): VkInstance
    {
        vkEnumerateInstanceExtensionProperties(null, $count, null);
        vkEnumerateInstanceExtensionProperties(null, $count, $available);
        $listed = array_map(fn (VkExtensionProperties $e): string => $e->extensionName, $available ?? []);
        $application = new VkApplicationInfo();
        $application->pApplicationName = 'venusian-vulkan';
        $application->apiVersion = VK_API_VERSION_1_1;
        $info = new VkInstanceCreateInfo();
        $info->pApplicationInfo = $application;
        if (in_array(VK_KHR_PORTABILITY_ENUMERATION_EXTENSION_NAME, $listed, true)) {
            $info->enabledExtensionCount = 1;
            $info->ppEnabledExtensionNames = [VK_KHR_PORTABILITY_ENUMERATION_EXTENSION_NAME];
            $info->flags = VK_INSTANCE_CREATE_ENUMERATE_PORTABILITY_BIT_KHR;
        }
        self::ok(vkCreateInstance($info, 0, $instance), 'vkCreateInstance');

        return $instance;
    }

    /**
     * Every physical device, and for each what choose() reads.
     *
     * @return array{list<VkPhysicalDevice>, list<array{name: string, type: int, family: ?int}>}
     *
     * @throws EngineException
     */
    private static function listed(VkInstance $instance): array
    {
        self::ok(vkEnumeratePhysicalDevices($instance, $count, null), 'vkEnumeratePhysicalDevices');
        self::ok(vkEnumeratePhysicalDevices($instance, $count, $physicals), 'vkEnumeratePhysicalDevices');
        $listed = [];
        foreach ($physicals ?? [] as $physical) {
            vkGetPhysicalDeviceProperties($physical, $properties);
            vkGetPhysicalDeviceQueueFamilyProperties($physical, $familyCount, null);
            vkGetPhysicalDeviceQueueFamilyProperties($physical, $familyCount, $families);
            $graphics = null;
            foreach ($families ?? [] as $index => $family) {
                if (($family->queueFlags & VK_QUEUE_GRAPHICS_BIT) !== 0 && $family->queueCount > 0) {
                    $graphics = $index;
                    break;
                }
            }
            $listed[] = ['name' => $properties->deviceName, 'type' => $properties->deviceType, 'family' => $graphics];
        }

        return [$physicals ?? [], $listed];
    }

    /** @throws EngineException */
    private function logical(): VkDevice
    {
        vkEnumerateDeviceExtensionProperties($this->physical, null, $count, null);
        vkEnumerateDeviceExtensionProperties($this->physical, null, $count, $available);
        $listed = array_map(fn (VkExtensionProperties $e): string => $e->extensionName, $available ?? []);
        $extensions = array_values(array_intersect([VK_KHR_PORTABILITY_SUBSET_EXTENSION_NAME], $listed));
        $queue = new VkDeviceQueueCreateInfo();
        $queue->queueFamilyIndex = $this->family;
        $queue->queueCount = 1;
        $queue->pQueuePriorities = [1.0];
        $info = new VkDeviceCreateInfo();
        $info->queueCreateInfoCount = 1;
        $info->pQueueCreateInfos = [$queue];
        $info->enabledExtensionCount = count($extensions);
        $info->ppEnabledExtensionNames = $extensions;
        self::ok(vkCreateDevice($this->physical, $info, 0, $device), 'vkCreateDevice');

        return $device;
    }
}
