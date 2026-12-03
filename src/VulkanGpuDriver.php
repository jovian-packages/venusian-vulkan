<?php

namespace Jovian\Rendering\Vulkan;

use WeakReference;
use VkSurfaceKHR;
use VkXlibSurfaceCreateInfoKHR;
use VkMetalSurfaceCreateInfoEXT;
use VkWaylandSurfaceCreateInfoKHR;
use Surface\Contracts\Gpu\Device;
use Surface\Contracts\Gpu\GpuDriver;
use Surface\Contracts\Gpu\SwapTarget;
use Surface\Contracts\Gpu\GpuException;

/**
 * The 'vulkan' GPU driver: one Vulkan device for the process, made before any place is lent, and the places it
 * presents into, known by their native handles. A place is lent as the create-info of a surface the driver makes on
 * its own instance: on macOS VkMetalSurfaceCreateInfoEXT, known by its layer; on Linux VkXlibSurfaceCreateInfoKHR,
 * known by its display and window, or VkWaylandSurfaceCreateInfoKHR, known by its display and surface.
 */
class VulkanGpuDriver implements GpuDriver
{
    protected static ?VulkanDevice $device = null;

    /** @var array<string, WeakReference<VulkanSwapTarget>> */
    protected array $targets = [];

    public function __construct()
    {
        $this->validateInstallation();
    }

    public function takes(): array
    {
        return [VkMetalSurfaceCreateInfoEXT::class, VkXlibSurfaceCreateInfoKHR::class, VkWaylandSurfaceCreateInfoKHR::class];
    }

    public function device(): Device
    {
        return self::$device ??= VulkanDevice::make();
    }

    /** @throws GpuException When the place is not one the driver takes, or the device's queue does not present there. */
    public function target(object $lent): SwapTarget
    {
        $handle = $this->handle($lent);
        foreach ($this->targets as $handle => $kept) {
            if (is_null($kept->get())) {
                unset($this->targets[$handle]);
            }
        }
        $target = ($this->targets[$handle] ?? null)?->get();
        if (is_null($target)) {
            /** @var VulkanDevice $device */
            $device = $this->device();
            $surface = $this->surface($device, $lent);
            $target = $this->over($device, $surface);
            $this->targets[$handle] = WeakReference::create($target);
        }

        return $target;
    }

    /**
     * The native handles of the place $lent describes.
     *
     * @throws GpuException When $lent is not a create-info the driver takes.
     */
    protected function handle(object $lent): string
    {
        return match (true) {
            $lent instanceof VkMetalSurfaceCreateInfoEXT => "metal:{$lent->pLayer}",
            $lent instanceof VkXlibSurfaceCreateInfoKHR => "xlib:{$lent->dpy}:{$lent->window}",
            $lent instanceof VkWaylandSurfaceCreateInfoKHR => "wayland:{$lent->display}:{$lent->surface}",
            default => throw new GpuException('The vulkan driver presents into a place lent as '.implode(', ', $this->takes()).', not a '.$lent::class.'.'),
        };
    }

    protected function surface(VulkanDevice $device, object $lent): VkSurfaceKHR
    {
        $surface = null;
        match (true) {
            $lent instanceof VkMetalSurfaceCreateInfoEXT => VulkanDevice::check(vkCreateMetalSurfaceEXT($device->instance, $lent, 0, $surface), 'vkCreateMetalSurfaceEXT'),
            $lent instanceof VkXlibSurfaceCreateInfoKHR => VulkanDevice::check(vkCreateXlibSurfaceKHR($device->instance, $lent, 0, $surface), 'vkCreateXlibSurfaceKHR'),
            $lent instanceof VkWaylandSurfaceCreateInfoKHR => VulkanDevice::check(vkCreateWaylandSurfaceKHR($device->instance, $lent, 0, $surface), 'vkCreateWaylandSurfaceKHR'),
        };

        return $surface;
    }

    protected function over(VulkanDevice $device, VkSurfaceKHR $surface): VulkanSwapTarget
    {
        VulkanDevice::check(vkGetPhysicalDeviceSurfaceSupportKHR($device->physical, $device->family, $surface, $supported), 'vkGetPhysicalDeviceSurfaceSupportKHR');
        if (! $supported) {
            vkDestroySurfaceKHR($device->instance, $surface, 0);

            throw new GpuException("The Vulkan device's queue family {$device->family} does not present to this place.");
        }
        vkGetPhysicalDeviceSurfaceFormatsKHR($device->physical, $surface, $count, null);
        vkGetPhysicalDeviceSurfaceFormatsKHR($device->physical, $surface, $count, $formats);
        $native = null;
        foreach ($formats as $format) {
            if (! is_null(VulkanFormats::texture($format->format))) {
                $native = $format->format;
                break;
            }
        }
        if (is_null($native)) {
            vkDestroySurfaceKHR($device->instance, $surface, 0);

            throw new GpuException('The place offers neither RGBA8 nor BGRA8.');
        }

        return new VulkanSwapTarget($device, $surface, $native);
    }

    protected function validateInstallation(): void
    {
        if (! function_exists('vkCreateInstance') || ! function_exists('vkCopyMemoryToImage') || ! function_exists('vkResetDescriptorPool')) {
            throw new GpuException("Missing ext-vulkan with vkCreateInstance(), vkCopyMemoryToImage() and vkResetDescriptorPool(): install it using 'pie install php-io-extensions/vulkan'");
        }
    }
}
