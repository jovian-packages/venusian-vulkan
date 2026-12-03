<?php

namespace Jovian\Rendering\Vulkan;

use VkShaderModule;
use Surface\Gpu\ShaderCode;
use Surface\Contracts\Gpu\Shader;

/** A Vulkan shader module, its entry point, and the code it was made from. */
class VulkanShader implements Shader
{
    public function __construct(
        public readonly VulkanDevice $device,
        public readonly VkShaderModule $module,
        public readonly string $entryPoint,
        public readonly ShaderCode $code,
    ) {}

    public function release(): void
    {
        vkDestroyShaderModule($this->device->device, $this->module, 0);
    }
}
