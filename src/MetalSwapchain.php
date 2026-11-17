<?php

namespace Jovian\Engines\Vulkan;

use CALayer;
use CAMetalLayer;
use NSView;
use VkMetalSurfaceCreateInfoEXT;
use VkSurfaceKHR;

/**
 * What the vulkan engine adds to a view a stage lends it on macOS: a child view of its own, the
 * size of the stage's, hosting a CAMetalLayer, and a Vulkan surface over that layer. MoltenVK
 * presents in a CAMetalLayer and nowhere else. The stage's own view is left as it was; release()
 * takes the child view away again.
 *
 * The view is ext-appkit's and the layer ext-metal's. Neither is a dependency of this package:
 * a surface is only made where both are loaded, and nothing else of ext-metal is used. MoltenVK
 * sets the layer's device and drawable size itself.
 */
class MetalSwapchain extends VulkanSwapchain
{
    protected readonly NSView $view;

    protected readonly CAMetalLayer $layer;

    protected float $scale = 0.0;

    protected function __construct(VKLogicalDevice $device, protected readonly NSView $stage)
    {
        parent::__construct($device);
        $this->layer = CAMetalLayer::layer();
        // the layer is set before the view wants one, so the view hosts it rather than making its own
        $this->view = NSView::initWithFrame($stage->bounds());
        $this->view->setLayer(CALayer::fromPointer($this->layer->pointer()));
        $this->view->setWantsLayer(true);
        $stage->addSubview($this->view);
    }

    /**
     * A surface over $stage, or null where the GPU cannot present to it: the stage is then shown on as pixels.
     *
     * @internal
     */
    public static function over(VKLogicalDevice $device, NSView $stage): ?self
    {
        $made = new self($device, $stage);
        $info = new VkMetalSurfaceCreateInfoEXT;
        $info->pLayer = $made->layer->pointer();
        if (vkCreateMetalSurfaceEXT($device->instance(), $info, 0, $surface) !== VK_SUCCESS) {
            $made->release();

            return null;
        }
        if (! $made->presentable($surface)) {
            vkDestroySurfaceKHR($device->instance(), $surface, 0);
            $made->release();

            return null;
        }
        $made->surface = $surface;

        return $made;
    }

    protected function reach(): ?VkSurfaceKHR
    {
        return $this->surface;
    }

    protected function place(float $scale): void
    {
        $this->view->setFrame($this->stage->bounds());
        if ($scale !== $this->scale) {
            $this->layer->setContentsScale($scale);
            $this->scale = $scale;
        }
    }

    protected function detach(): void
    {
        if (! is_null($this->surface)) {
            vkDestroySurfaceKHR($this->device->instance(), $this->surface, 0);
        }
        $this->view->removeFromSuperview();
    }
}
