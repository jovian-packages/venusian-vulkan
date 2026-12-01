<?php

namespace Jovian\Rendering\Vulkan\Presenters;

use Jovian\Rendering\Vulkan\Graphics\VulkanDevice;
use QWidget;
use Surface\Contracts\Graphics\GraphicsEngine;
use Surface\Contracts\Graphics\GraphicsException;
use Surface\Contracts\Graphics\NativeHandle;
use Surface\Contracts\Graphics\NativeStage;
use Surface\Contracts\Graphics\Presenter;
use WeakMap;

/**
 * The vulkan engine on a stage that lends a Qt widget (kind qt.widget), on every platform Qt runs on: Qt makes
 * the surface, in a window of its own inside the widget, on the engine's instance. Needs ext-qt, built with
 * Vulkan; this package suggests it and takes such a stage only where it is loaded.
 */
final class QtPresenter implements Presenter
{
    /** @var WeakMap<VulkanDevice, QtAdoption>|null Qt's adoption of each engine's instance */
    private ?WeakMap $adoptions = null;

    /** @param ?string $loader vulkan.backend.graphics.loader: the Vulkan loader Qt opens, where QT_VULKAN_LIB names none */
    public function __construct(private readonly ?string $loader = null) {}

    public function name(): string
    {
        return 'vulkan.qt.widget';
    }

    public function engine(): string
    {
        return 'vulkan';
    }

    public function takes(NativeHandle $handle): bool
    {
        return $handle->kind === 'qt.widget'
            && extension_loaded('qt')
            && class_exists(\QVulkanInstance::class, false)
            && $handle->native instanceof QWidget;
    }

    /** @throws GraphicsException */
    public function open(GraphicsEngine $engine, NativeStage $stage): QtSwapchain
    {
        $engine instanceof VulkanDevice || throw new GraphicsException('[vulkan.qt.widget] presents the vulkan engine only, not ['.$engine->name().'].');
        if (! is_null($this->loader) && $this->loader !== '' && in_array(getenv('QT_VULKAN_LIB'), [false, ''], true)) {
            putenv("QT_VULKAN_LIB={$this->loader}");
        }
        $this->adoptions ??= new WeakMap();
        $adoption = $this->adoptions[$engine] ??= new QtAdoption($engine);

        return new QtSwapchain($engine, $stage->nativeHandle()->native, $adoption);
    }
}
