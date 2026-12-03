<?php

namespace Jovian\Rendering\Vulkan;

use VkCommandBuffer;
use VkDescriptorPool;
use Surface\Gpu\PassSpec;
use Surface\Contracts\Gpu\CopyPass;
use Surface\Contracts\Gpu\Commands;
use Surface\Contracts\Gpu\RenderPass;

/**
 * One Vulkan command buffer. Its passes run in order, a barrier between each; submit() hands it to the queue, waits
 * for it, then frees what its passes made and resets its descriptor pool for the next batch.
 */
class VulkanCommands implements Commands
{
    /** @var list<\Closure> what to free once the batch is done */
    protected array $afterwards = [];

    protected ?VkDescriptorPool $pool = null;

    public function __construct(
        protected readonly VulkanDevice $device,
        public readonly VkCommandBuffer $buffer,
    ) {}

    public function render(PassSpec $spec): RenderPass
    {
        foreach ([$spec->color, $spec->resolve, $spec->stencil] as $texture) {
            if (! is_null($texture)) {
                $this->device->mine($texture);
            }
        }

        return new VulkanRenderPass($this->device, $this, $spec);
    }

    public function copy(): CopyPass
    {
        $this->device->barrier($this->buffer);

        return new VulkanCopyPass($this->device, $this);
    }

    public function submit(): void
    {
        try {
            $this->device->finish($this->buffer);
        } finally {
            foreach ($this->afterwards as $free) {
                $free();
            }
            $this->afterwards = [];
            if (! is_null($this->pool)) {
                $this->device->returnPool($this->pool);
                $this->pool = null;
            }
        }
    }

    /** The batch's descriptor pool. */
    public function pool(): VkDescriptorPool
    {
        return $this->pool ??= $this->device->descriptorPool();
    }

    /** Frees something a pass made once the batch is done. */
    public function afterwards(\Closure $free): void
    {
        $this->afterwards[] = $free;
    }
}
