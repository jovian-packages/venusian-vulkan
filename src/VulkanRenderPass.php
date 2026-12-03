<?php

namespace Jovian\Rendering\Vulkan;

use VkRect2D;
use VkViewport;
use VkClearValue;
use VkClearColorValue;
use VkWriteDescriptorSet;
use VkDescriptorImageInfo;
use VkDescriptorBufferInfo;
use VkRenderPassBeginInfo;
use VkFramebufferCreateInfo;
use VkClearDepthStencilValue;
use InvalidArgumentException;
use VkDescriptorSetAllocateInfo;
use Surface\Gpu\PassSpec;
use Surface\Contracts\Gpu\Buffer;
use Surface\Contracts\Gpu\Sampler;
use Surface\Contracts\Gpu\Texture;
use Surface\Contracts\Gpu\Pipeline;
use Surface\Contracts\Gpu\RenderPass;
use Surface\Contracts\Gpu\IndexFormat;
use Surface\Contracts\Gpu\ShaderStage;
use Surface\Contracts\Gpu\GpuException;

/**
 * A Vulkan render pass, recorded and run at end(): the uniform blocks reach a buffer by vkCmdUpdateBuffer, which
 * Vulkan takes only outside a pass, so at end() every block is written, then the pass begins and its calls are issued
 * in order. The viewport is of negative height, so +Y of clip space is up and the target's first row is its top. Each
 * draw binds the four descriptor sets of its pipeline: vertex textures, vertex uniform blocks, fragment textures,
 * fragment uniform blocks.
 */
class VulkanRenderPass implements RenderPass
{
    /** @var list<array{string, mixed...}> the calls, in order */
    protected array $calls = [];

    public function __construct(
        protected readonly VulkanDevice $device,
        protected readonly VulkanCommands $commands,
        protected readonly PassSpec $spec,
    ) {}

    public function pipeline(Pipeline $pipeline): void
    {
        $this->device->mine($pipeline);
        /** @var VulkanPipeline $pipeline */
        $wanted = $pipeline->spec;
        /** @var VulkanTexture $color */
        $color = $this->spec->color;
        if ($wanted->format !== $color->format()) {
            throw GpuException::pipelineNotForPass('color format', $wanted->format->name, $color->format()->name);
        }
        if ($wanted->samples !== $color->samples) {
            throw GpuException::pipelineNotForPass('sample count', (string) $wanted->samples, (string) $color->samples);
        }
        if (is_null($wanted->stencil) !== is_null($this->spec->stencil)) {
            throw GpuException::pipelineNotForPass('stencil target', is_null($wanted->stencil) ? 'none' : 'one', is_null($this->spec->stencil) ? 'none' : 'one');
        }
        $this->calls[] = ['pipeline', $pipeline];
    }

    public function viewport(float $x, float $y, float $width, float $height): void
    {
        $this->calls[] = ['viewport', $x, $y, $width, $height];
    }

    public function scissor(int $x, int $y, int $width, int $height): void
    {
        [$targetWidth, $targetHeight] = $this->spec->color->size();
        $left = min($targetWidth, max(0, $x));
        $top = min($targetHeight, max(0, $y));
        $this->calls[] = ['scissor', $left, $top, max($left, min($targetWidth, $x + $width)) - $left, max($top, min($targetHeight, $y + $height)) - $top];
    }

    public function stencilReference(int $reference): void
    {
        if ($reference < 0 || $reference > 0xFF) {
            throw new InvalidArgumentException("A stencil reference is 0 to 255, got {$reference}.");
        }
        $this->calls[] = ['reference', $reference];
    }

    public function vertices(int $slot, Buffer $buffer, int $offset = 0): void
    {
        $this->device->mine($buffer);
        $this->calls[] = ['vertices', $slot, $buffer, $offset];
    }

    public function indices(Buffer $buffer, IndexFormat $format, int $offset = 0): void
    {
        $this->device->mine($buffer);
        $this->calls[] = ['indices', $buffer, $format, $offset];
    }

    public function textures(ShaderStage $stage, int $slot, Texture $texture, Sampler $sampler): void
    {
        $this->device->mine($texture);
        $this->device->mine($sampler);
        $this->calls[] = ['texture', $stage, $slot, $texture, $sampler];
    }

    public function uniforms(ShaderStage $stage, int $slot, string $values): void
    {
        $this->calls[] = ['uniforms', $stage, $slot, $values];
    }

    public function draw(int $vertices, int $instances = 1, int $firstVertex = 0): void
    {
        $this->calls[] = ['draw', $vertices, $instances, $firstVertex];
    }

    public function drawIndexed(int $indices, int $instances = 1, int $firstIndex = 0): void
    {
        $this->calls[] = ['indexed', $indices, $instances, $firstIndex];
    }

    /** Writes the uniform blocks, then begins the pass and issues its calls. */
    public function end(): void
    {
        $commands = $this->commands->buffer;
        $device = $this->device->device;
        $blocks = $this->uniformBlocks();
        $this->device->barrier($commands);
        /** @var VulkanTexture $color */
        $color = $this->spec->color;
        [$width, $height] = $color->size();
        $resolves = ! is_null($this->spec->resolve);
        $stencil = ! is_null($this->spec->stencil);
        $pass = $this->device->renderPass($color->native, $color->samples, $stencil, $resolves, VulkanFormats::load($this->spec->load), VulkanFormats::load($this->spec->stencilLoad));
        $views = [$color->view];
        if ($resolves) {
            /** @var VulkanTexture $resolve */
            $resolve = $this->spec->resolve;
            $views[] = $resolve->view;
        }
        if ($stencil) {
            /** @var VulkanTexture $target */
            $target = $this->spec->stencil;
            $views[] = $target->view;
        }
        $framebuffer = new VkFramebufferCreateInfo();
        $framebuffer->renderPass = $pass;
        $framebuffer->attachmentCount = count($views);
        $framebuffer->pAttachments = $views;
        $framebuffer->width = $width;
        $framebuffer->height = $height;
        $framebuffer->layers = 1;
        VulkanDevice::check(vkCreateFramebuffer($device, $framebuffer, 0, $made), 'vkCreateFramebuffer');
        $this->commands->afterwards(fn () => vkDestroyFramebuffer($device, $made, 0));
        $clears = [];
        $clearColor = new VkClearValue();
        $clearColor->color = new VkClearColorValue();
        $clearColor->color->float32 = [$this->spec->clear->red, $this->spec->clear->green, $this->spec->clear->blue, $this->spec->clear->alpha];
        $clears[] = $clearColor;
        if ($resolves) {
            $clears[] = $clearColor;
        }
        if ($stencil) {
            $clearStencil = new VkClearValue();
            $clearStencil->depthStencil = new VkClearDepthStencilValue();
            $clearStencil->depthStencil->depth = 1.0;
            $clearStencil->depthStencil->stencil = $this->spec->stencilClear;
            $clears[] = $clearStencil;
        }
        $begin = new VkRenderPassBeginInfo();
        $begin->renderPass = $pass;
        $begin->framebuffer = $made;
        $begin->renderArea->extent->width = $width;
        $begin->renderArea->extent->height = $height;
        $begin->clearValueCount = count($clears);
        $begin->pClearValues = $clears;
        vkCmdBeginRenderPass($commands, $begin, VK_SUBPASS_CONTENTS_INLINE);
        $this->setViewport(0.0, 0.0, $width, $height);
        $this->setScissor(0, 0, $width, $height);
        $pipeline = null;
        $indices = null;
        $bound = [];
        foreach ($this->calls as $index => $call) {
            match ($call[0]) {
                'pipeline' => [$pipeline = $call[1], vkCmdBindPipeline($commands, VK_PIPELINE_BIND_POINT_GRAPHICS, $call[1]->for($resolves))],
                'viewport' => $this->setViewport($call[1], $call[2], $call[3], $call[4]),
                'scissor' => $this->setScissor($call[1], $call[2], $call[3], $call[4]),
                'reference' => vkCmdSetStencilReference($commands, VK_STENCIL_FACE_FRONT_AND_BACK, $call[1]),
                'vertices' => vkCmdBindVertexBuffers($commands, $call[1], 1, [$call[2]->buffer], [$call[3]]),
                'indices' => [$indices = $call, vkCmdBindIndexBuffer($commands, $call[1]->buffer, $call[3], VulkanFormats::index($call[2]))],
                'texture' => $bound[$call[1]->name]['textures'][$call[2]] = [$call[3], $call[4]],
                'uniforms' => $bound[$call[1]->name]['uniforms'][$call[2]] = $blocks[$index],
                'draw' => [$this->bind($pipeline, $bound), vkCmdDraw($commands, $call[1], $call[2], $call[3], 0)],
                'indexed' => [$this->bind($pipeline, $bound), vkCmdDrawIndexed($commands, $call[1], $call[2], $call[3], 0, 0)],
            };
        }
        vkCmdEndRenderPass($commands);
        $this->device->barrier($commands);
    }

    /**
     * Writes every uniform block of the pass into one uniform buffer, outside the pass, each at an offset Vulkan's
     * alignment takes.
     *
     * @return array<int, array{\VkBuffer, int, int}> by the index of its uniforms() call: the buffer, the offset, the length
     */
    protected function uniformBlocks(): array
    {
        $offsets = [];
        $size = 0;
        foreach ($this->calls as $index => $call) {
            if ($call[0] === 'uniforms') {
                $offsets[$index] = $size;
                $length = strlen($call[3]) + (4 - strlen($call[3]) % 4) % 4;
                $size += $length + ($this->device->uniformAlignment - $length % $this->device->uniformAlignment) % $this->device->uniformAlignment;
            }
        }
        if ($offsets === []) {
            return [];
        }
        $device = $this->device->device;
        [$buffer, $memory] = $this->device->rawBuffer($size, VK_BUFFER_USAGE_UNIFORM_BUFFER_BIT | VK_BUFFER_USAGE_TRANSFER_DST_BIT, VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT);
        $this->commands->afterwards(function () use ($device, $buffer, $memory): void {
            vkDestroyBuffer($device, $buffer, 0);
            vkFreeMemory($device, $memory, 0);
        });
        $blocks = [];
        foreach ($offsets as $index => $offset) {
            $values = $this->calls[$index][3];
            $values .= str_repeat("\0", (4 - strlen($values) % 4) % 4);
            vkCmdUpdateBuffer($this->commands->buffer, $buffer, $offset, strlen($values), $values);
            $blocks[$index] = [$buffer, $offset, strlen($values)];
        }

        return $blocks;
    }

    /** Allocates and writes the four descriptor sets of the bound pipeline and binds them. */
    protected function bind(?VulkanPipeline $pipeline, array $bound): void
    {
        $pipeline ?? throw new GpuException('A pass draws only after pipeline() names one.');
        $device = $this->device->device;
        $allocate = new VkDescriptorSetAllocateInfo();
        $allocate->descriptorPool = $this->commands->pool();
        $allocate->descriptorSetCount = 4;
        $allocate->pSetLayouts = $pipeline->sets;
        VulkanDevice::check(vkAllocateDescriptorSets($device, $allocate, $sets), 'vkAllocateDescriptorSets');
        $writes = [];
        foreach ([[ShaderStage::VERTEX, 0], [ShaderStage::FRAGMENT, 2]] as [$stage, $first]) {
            $code = $stage === ShaderStage::VERTEX ? $pipeline->spec->vertex->code : $pipeline->spec->fragment->code;
            for ($slot = 0; $slot < $code->textureSlots; $slot++) {
                [$texture, $sampler] = $bound[$stage->name]['textures'][$slot] ?? throw new GpuException("No texture is bound at {$stage->name} texture slot {$slot}.");
                $image = new VkDescriptorImageInfo();
                $image->sampler = $sampler->sampler;
                $image->imageView = $texture->view;
                $image->imageLayout = VK_IMAGE_LAYOUT_GENERAL;
                $write = new VkWriteDescriptorSet();
                $write->dstSet = $sets[$first];
                $write->dstBinding = $slot;
                $write->descriptorCount = 1;
                $write->descriptorType = VK_DESCRIPTOR_TYPE_COMBINED_IMAGE_SAMPLER;
                $write->pImageInfo = [$image];
                $writes[] = $write;
            }
            for ($slot = 0; $slot < $code->uniformSlots; $slot++) {
                [$buffer, $offset, $length] = $bound[$stage->name]['uniforms'][$slot] ?? throw new GpuException("No uniform block is pushed at {$stage->name} uniform slot {$slot}.");
                $info = new VkDescriptorBufferInfo();
                $info->buffer = $buffer;
                $info->offset = $offset;
                $info->range = $length;
                $write = new VkWriteDescriptorSet();
                $write->dstSet = $sets[$first + 1];
                $write->dstBinding = $slot;
                $write->descriptorCount = 1;
                $write->descriptorType = VK_DESCRIPTOR_TYPE_UNIFORM_BUFFER;
                $write->pBufferInfo = [$info];
                $writes[] = $write;
            }
        }
        if ($writes !== []) {
            vkUpdateDescriptorSets($device, count($writes), $writes, 0, []);
        }
        vkCmdBindDescriptorSets($this->commands->buffer, VK_PIPELINE_BIND_POINT_GRAPHICS, $pipeline->layout, 0, 4, $sets, 0, []);
    }

    /** A viewport in the target's pixels from its first row, given Vulkan with a negative height so +Y is up. */
    protected function setViewport(float $x, float $y, float $width, float $height): void
    {
        $viewport = new VkViewport();
        $viewport->x = $x;
        $viewport->y = $y + $height;
        $viewport->width = $width;
        $viewport->height = -$height;
        $viewport->minDepth = 0.0;
        $viewport->maxDepth = 1.0;
        vkCmdSetViewport($this->commands->buffer, 0, 1, [$viewport]);
    }

    protected function setScissor(int $x, int $y, int $width, int $height): void
    {
        $rect = new VkRect2D();
        $rect->offset->x = $x;
        $rect->offset->y = $y;
        $rect->extent->width = $width;
        $rect->extent->height = $height;
        vkCmdSetScissor($this->commands->buffer, 0, 1, [$rect]);
    }
}
