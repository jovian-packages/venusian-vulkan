<?php

declare(strict_types=1);

use Jovian\Rendering\Vulkan\Providers\VenusianVulkanServiceProvider;
use Surface\Core\Providers\TopsideServiceProvider;
use Surface\Graphics\DrawList;
use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;

/*
 * venusian-vulkan's tests run on their own: this package, venusian/topside and ext-vulkan, on the machine's
 * graphics card. Nothing from another jovian package.
 */

extension_loaded('vulkan') || throw new RuntimeException('ext-vulkan is not loaded in this PHP; these tests need it.');

pest()->beforeEach(function (): void {
    $this->app = vulkanApp();
})->in('Engine');

/** A framework core with topside's providers and this package's, booted. */
function vulkanApp(): RenderedInstance
{
    $app = new RenderedInstance(sys_get_temp_dir());
    $app->registerInstance('config', new Repository(['app' => ['name' => 'venusian-vulkan-tests']]));
    $app->register(TopsideServiceProvider::class);
    $app->register(VenusianVulkanServiceProvider::class);
    $app->boot();

    return $app;
}

/** The list of a tree with nothing in it but a group, from the recorder named. */
function emptyList(string $recorder): DrawList
{
    $recorder = app('graphics.recorders')->driver($recorder);
    $root = $recorder->group();
    $root->add($recorder->group());

    return $recorder->list($root);
}
