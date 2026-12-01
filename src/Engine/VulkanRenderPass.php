<?php

namespace Jovian\Rendering\Vulkan\Engine;

use Surface\Contracts\Engines\EngineException;
use VkAttachmentDescription;
use VkAttachmentReference;
use VkDevice;
use VkRenderPass;
use VkRenderPassCreateInfo;
use VkSubpassDependency;
use VkSubpassDescription;

/**
 * The pass every frame draws in: a colour attachment and a stencil of $samples samples, both cleared as it
 * begins, resolved into the frame's image. With one sample the frame's image is the colour attachment. The pass
 * leaves the frame's image ready to be copied from.
 */
final class VulkanRenderPass
{
    /** The frame image's format: eight bits a channel, blue first in memory. */
    public readonly int $format;

    public readonly VkRenderPass $handle;

    /** @throws EngineException */
    public function __construct(VkDevice $device, public readonly int $samples, public readonly int $stencilFormat)
    {
        $this->format = VK_FORMAT_B8G8R8A8_UNORM;
        $multi = $samples > 1;

        $colour = new VkAttachmentDescription();
        $colour->format = $this->format;
        $colour->samples = $samples;
        $colour->loadOp = VK_ATTACHMENT_LOAD_OP_CLEAR;
        $colour->storeOp = $multi ? VK_ATTACHMENT_STORE_OP_DONT_CARE : VK_ATTACHMENT_STORE_OP_STORE;
        $colour->stencilLoadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
        $colour->stencilStoreOp = VK_ATTACHMENT_STORE_OP_DONT_CARE;
        $colour->initialLayout = VK_IMAGE_LAYOUT_UNDEFINED;
        $colour->finalLayout = $multi ? VK_IMAGE_LAYOUT_COLOR_ATTACHMENT_OPTIMAL : VK_IMAGE_LAYOUT_TRANSFER_SRC_OPTIMAL;

        $stencil = new VkAttachmentDescription();
        $stencil->format = $stencilFormat;
        $stencil->samples = $samples;
        $stencil->loadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
        $stencil->storeOp = VK_ATTACHMENT_STORE_OP_DONT_CARE;
        $stencil->stencilLoadOp = VK_ATTACHMENT_LOAD_OP_CLEAR;
        $stencil->stencilStoreOp = VK_ATTACHMENT_STORE_OP_DONT_CARE;
        $stencil->initialLayout = VK_IMAGE_LAYOUT_UNDEFINED;
        $stencil->finalLayout = VK_IMAGE_LAYOUT_DEPTH_STENCIL_ATTACHMENT_OPTIMAL;

        $colourRef = new VkAttachmentReference();
        $colourRef->attachment = 0;
        $colourRef->layout = VK_IMAGE_LAYOUT_COLOR_ATTACHMENT_OPTIMAL;
        $stencilRef = new VkAttachmentReference();
        $stencilRef->attachment = 1;
        $stencilRef->layout = VK_IMAGE_LAYOUT_DEPTH_STENCIL_ATTACHMENT_OPTIMAL;

        $subpass = new VkSubpassDescription();
        $subpass->pipelineBindPoint = VK_PIPELINE_BIND_POINT_GRAPHICS;
        $subpass->colorAttachmentCount = 1;
        $subpass->pColorAttachments = [$colourRef];
        $subpass->pDepthStencilAttachment = $stencilRef;
        $attachments = [$colour, $stencil];
        if ($multi) {
            $resolved = new VkAttachmentDescription();
            $resolved->format = $this->format;
            $resolved->samples = VK_SAMPLE_COUNT_1_BIT;
            $resolved->loadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
            $resolved->storeOp = VK_ATTACHMENT_STORE_OP_STORE;
            $resolved->stencilLoadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
            $resolved->stencilStoreOp = VK_ATTACHMENT_STORE_OP_DONT_CARE;
            $resolved->initialLayout = VK_IMAGE_LAYOUT_UNDEFINED;
            $resolved->finalLayout = VK_IMAGE_LAYOUT_TRANSFER_SRC_OPTIMAL;
            $resolvedRef = new VkAttachmentReference();
            $resolvedRef->attachment = 2;
            $resolvedRef->layout = VK_IMAGE_LAYOUT_COLOR_ATTACHMENT_OPTIMAL;
            $subpass->pResolveAttachments = [$resolvedRef];
            $attachments[] = $resolved;
        }

        $in = new VkSubpassDependency();
        $in->srcSubpass = VK_SUBPASS_EXTERNAL;
        $in->dstSubpass = 0;
        $in->srcStageMask = VK_PIPELINE_STAGE_ALL_COMMANDS_BIT;
        $in->srcAccessMask = VK_ACCESS_MEMORY_WRITE_BIT;
        $in->dstStageMask = VK_PIPELINE_STAGE_ALL_GRAPHICS_BIT;
        $in->dstAccessMask = VK_ACCESS_MEMORY_READ_BIT | VK_ACCESS_MEMORY_WRITE_BIT;
        $out = new VkSubpassDependency();
        $out->srcSubpass = 0;
        $out->dstSubpass = VK_SUBPASS_EXTERNAL;
        $out->srcStageMask = VK_PIPELINE_STAGE_ALL_GRAPHICS_BIT;
        $out->srcAccessMask = VK_ACCESS_MEMORY_WRITE_BIT;
        $out->dstStageMask = VK_PIPELINE_STAGE_ALL_COMMANDS_BIT;
        $out->dstAccessMask = VK_ACCESS_MEMORY_READ_BIT | VK_ACCESS_MEMORY_WRITE_BIT;

        $info = new VkRenderPassCreateInfo();
        $info->attachmentCount = count($attachments);
        $info->pAttachments = $attachments;
        $info->subpassCount = 1;
        $info->pSubpasses = [$subpass];
        $info->dependencyCount = 2;
        $info->pDependencies = [$in, $out];
        VulkanDevice::ok(vkCreateRenderPass($device, $info, 0, $pass), 'vkCreateRenderPass');
        $this->handle = $pass;
    }

    /** The aspect of the stencil view: the stencil alone, or depth and stencil for a combined format. */
    public function stencilAspect(): int
    {
        return $this->stencilFormat === VK_FORMAT_S8_UINT
            ? VK_IMAGE_ASPECT_STENCIL_BIT
            : VK_IMAGE_ASPECT_DEPTH_BIT | VK_IMAGE_ASPECT_STENCIL_BIT;
    }

    public function release(VkDevice $device): void
    {
        vkDestroyRenderPass($device, $this->handle, 0);
    }
}
