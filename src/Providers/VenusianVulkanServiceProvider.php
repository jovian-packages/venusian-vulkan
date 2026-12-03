<?php

namespace Jovian\Rendering\Vulkan\Providers;

use Surface\Gpu\Gpu;
use Voyager\NutsAndBolts\ServiceProvider;
use Jovian\Rendering\Vulkan\VulkanGpuDriver;

/** Registers the 'vulkan' GPU driver with topside's GPU component. Registering builds nothing. */
class VenusianVulkanServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gpu::extend('vulkan', fn () => new VulkanGpuDriver());
    }
}
