<?php

namespace Jovian\Rendering\Vulkan;

use VkPipeline;
use VkPipelineLayout;
use VkDescriptorSetLayout;
use Surface\Gpu\PipelineSpec;
use Surface\Contracts\Gpu\Pipeline;

/**
 * A Vulkan pipeline for the shape of pass its spec states, with its layout of four descriptor sets: vertex textures,
 * vertex uniform blocks, fragment textures, fragment uniform blocks. Vulkan fixes whether the pass resolves into the
 * pipeline, so the resolving one is made the first time a resolving pass asks for it.
 */
class VulkanPipeline implements Pipeline
{
    /** @var array<int, VkPipeline> the pipeline for a pass that does not resolve (0) and one that does (1) */
    protected array $made = [];

    /** @param list<VkDescriptorSetLayout> $sets */
    public function __construct(
        public readonly VulkanDevice $device,
        public readonly PipelineSpec $spec,
        public readonly VkPipelineLayout $layout,
        public readonly array $sets,
        VkPipeline $plain,
    ) {
        $this->made[0] = $plain;
    }

    /** The pipeline for a pass that resolves or does not. */
    public function for(bool $resolves): VkPipeline
    {
        return $this->made[(int) $resolves] ??= $this->device->graphics($this, $resolves);
    }

    public function release(): void
    {
        $device = $this->device->device;
        foreach ($this->made as $pipeline) {
            vkDestroyPipeline($device, $pipeline, 0);
        }
        vkDestroyPipelineLayout($device, $this->layout, 0);
        foreach ($this->sets as $set) {
            vkDestroyDescriptorSetLayout($device, $set, 0);
        }
    }
}
