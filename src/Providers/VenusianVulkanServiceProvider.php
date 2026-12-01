<?php

namespace Jovian\Rendering\Vulkan\Providers;

use Jovian\Rendering\Vulkan\Engine\VulkanEngine;
use Surface\Engines\EngineManager;
use Voyager\Contracts\Core\FrameworkCore;
use Voyager\NutsAndBolts\ServiceProvider;

class VenusianVulkanServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving('engines', function (EngineManager $engines): void {
            $engines->extend('vulkan', fn (FrameworkCore $app) => new VulkanEngine(
                $app->make('config')->get('vulkan.engine.device'),
                (int) $app->make('config')->get('vulkan.engine.samples', 4),
            ));
        });
    }

    public function boot(): void
    {
        $source = realpath($raw = __DIR__.'/../../config/vulkan.php') ?: $raw;
        $this->publishes([$source => $this->app->configPath('vulkan.php')], 'vulkan-config');
        $this->mergeConfigFrom($source, 'vulkan');
    }
}
