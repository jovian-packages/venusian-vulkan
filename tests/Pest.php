<?php

declare(strict_types=1);

use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Core\Providers\TopsideServiceProvider;
use Jovian\Rendering\Vulkan\Providers\VenusianVulkanServiceProvider;

/*
| A real framework core with topside and this package's provider: the device is reached through topside's GPU
| manager. Every test draws on the card; none presents and none opens a window. ext-posi, the suite's alone, writes the
| memory a test hands over and reads the pixels read() answers.
*/

extension_loaded('vulkan') || throw new RuntimeException('ext-vulkan is not loaded in this PHP; these tests need it.');

pest()->beforeEach(function (): void {
    $this->app = core();
    try {
        device();
    } catch (Surface\Contracts\Gpu\GpuException) {
        $this->markTestSkipped('This machine has no Vulkan device.');
    }
})->afterEach(function (): void {
    freeMemory();
})->in('Unit');

/** A booted framework core with topside's providers and this package's, its GPU driver 'vulkan'. */
function core(): RenderedInstance
{
    $app = new RenderedInstance(sys_get_temp_dir());
    $app->registerInstance('config', new Repository([
        'app' => ['name' => 'venusian-vulkan-tests'],
        'main' => ['title' => 'Vulkan Tests'],
        'gpu' => ['default' => 'vulkan'],
    ]));
    $app->register(TopsideServiceProvider::class);
    $app->register(VenusianVulkanServiceProvider::class);
    $app->boot();

    return $app;
}

require_once __DIR__.'/Support/card.php';
