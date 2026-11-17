<?php

namespace Jovian\Engines\Vulkan;

use Surface\Contracts\Graphics\ActorStage;
use Surface\Contracts\Rendering\Framebuffers\FormatSpec;
use Surface\Contracts\Rendering\Framebuffers\Region;
use Surface\Graphics\PainterSurface;

/**
 * A vulkan surface: a framebuffer on the GPU and the painter that draws into it. On a stage that
 * lends an NSView, a Qt widget or a GTK overlay it is shown by the GPU, through what the engine
 * added there; on any other stage as pixels, through the stage.
 */
class VulkanSurface extends PainterSurface
{
    public function __construct(
        VKLogicalDevice $engine,
        protected readonly VulkanFramebuffer $framebuffer,
        VulkanPainter $painter,
        ?ActorStage $stage = null,
        protected readonly ?VulkanPresenter $presenter = null,
    ) {
        parent::__construct($engine, $painter, $stage);
    }

    public function width(): int
    {
        return $this->framebuffer->width();
    }

    public function height(): int
    {
        return $this->framebuffer->height();
    }

    public function format(): FormatSpec
    {
        return $this->framebuffer->format();
    }

    /** @throws VulkanException */
    public function read(): string
    {
        return $this->framebuffer->pixels(Region::wholeSurface($this->width(), $this->height()));
    }

    /** The framebuffer on the GPU. */
    public function paintTarget(): VulkanFramebuffer
    {
        return $this->framebuffer;
    }

    /**
     * Through the swapchain, by the GPU: nothing comes back to the CPU. On a paced stage this runs
     * once a refresh. Without a swapchain, as pixels through the stage.
     *
     * @throws VulkanException
     */
    protected function show(): void
    {
        if (is_null($this->presenter)) {
            parent::show();

            return;
        }
        if ($this->presenter->show($this->framebuffer, $this->stage->pixelScale())) {
            $this->shown++;
        }
    }
}
