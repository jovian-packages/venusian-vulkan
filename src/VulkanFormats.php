<?php

namespace Jovian\Rendering\Vulkan;

use Surface\Contracts\Gpu\VertexRate;
use Surface\Contracts\Gpu\LoadAction;
use Surface\Contracts\Gpu\IndexFormat;
use Surface\Contracts\Gpu\BlendFactor;
use Surface\Contracts\Gpu\VertexFormat;
use Surface\Contracts\Gpu\TextureFormat;
use Surface\Contracts\Gpu\PrimitiveKind;
use Surface\Contracts\Gpu\SamplerFilter;
use Surface\Contracts\Gpu\BlendOperation;
use Surface\Contracts\Gpu\SamplerAddress;
use Surface\Contracts\Gpu\CompareFunction;
use Surface\Contracts\Gpu\StencilOperation;

/** Each case of topside's GPU enums as Vulkan names it. */
class VulkanFormats
{
    /** The two color formats; the depth-stencil format is the device's to choose. */
    public static function color(TextureFormat $format): int
    {
        return match ($format) {
            TextureFormat::RGBA8 => VK_FORMAT_R8G8B8A8_UNORM,
            TextureFormat::BGRA8 => VK_FORMAT_B8G8R8A8_UNORM,
        };
    }

    /** The texture format of a Vulkan color format, or null for one topside has no case for. */
    public static function texture(int $format): ?TextureFormat
    {
        return match ($format) {
            VK_FORMAT_R8G8B8A8_UNORM => TextureFormat::RGBA8,
            VK_FORMAT_B8G8R8A8_UNORM => TextureFormat::BGRA8,
            default => null,
        };
    }

    /** The sample count flag of $count samples. */
    public static function samples(int $count): int
    {
        return match ($count) {
            1 => VK_SAMPLE_COUNT_1_BIT,
            2 => VK_SAMPLE_COUNT_2_BIT,
            4 => VK_SAMPLE_COUNT_4_BIT,
            8 => VK_SAMPLE_COUNT_8_BIT,
        };
    }

    public static function load(LoadAction $action): int
    {
        return match ($action) {
            LoadAction::CLEAR => VK_ATTACHMENT_LOAD_OP_CLEAR,
            LoadAction::LOAD => VK_ATTACHMENT_LOAD_OP_LOAD,
        };
    }

    public static function blendFactor(BlendFactor $factor): int
    {
        return match ($factor) {
            BlendFactor::ZERO => VK_BLEND_FACTOR_ZERO,
            BlendFactor::ONE => VK_BLEND_FACTOR_ONE,
            BlendFactor::SOURCE_COLOR => VK_BLEND_FACTOR_SRC_COLOR,
            BlendFactor::ONE_MINUS_SOURCE_COLOR => VK_BLEND_FACTOR_ONE_MINUS_SRC_COLOR,
            BlendFactor::DESTINATION_COLOR => VK_BLEND_FACTOR_DST_COLOR,
            BlendFactor::ONE_MINUS_DESTINATION_COLOR => VK_BLEND_FACTOR_ONE_MINUS_DST_COLOR,
            BlendFactor::SOURCE_ALPHA => VK_BLEND_FACTOR_SRC_ALPHA,
            BlendFactor::ONE_MINUS_SOURCE_ALPHA => VK_BLEND_FACTOR_ONE_MINUS_SRC_ALPHA,
            BlendFactor::DESTINATION_ALPHA => VK_BLEND_FACTOR_DST_ALPHA,
            BlendFactor::ONE_MINUS_DESTINATION_ALPHA => VK_BLEND_FACTOR_ONE_MINUS_DST_ALPHA,
        };
    }

    public static function blendOperation(BlendOperation $operation): int
    {
        return match ($operation) {
            BlendOperation::ADD => VK_BLEND_OP_ADD,
            BlendOperation::SUBTRACT => VK_BLEND_OP_SUBTRACT,
            BlendOperation::REVERSE_SUBTRACT => VK_BLEND_OP_REVERSE_SUBTRACT,
            BlendOperation::MIN => VK_BLEND_OP_MIN,
            BlendOperation::MAX => VK_BLEND_OP_MAX,
        };
    }

    public static function compare(CompareFunction $function): int
    {
        return match ($function) {
            CompareFunction::NEVER => VK_COMPARE_OP_NEVER,
            CompareFunction::LESS => VK_COMPARE_OP_LESS,
            CompareFunction::EQUAL => VK_COMPARE_OP_EQUAL,
            CompareFunction::LESS_OR_EQUAL => VK_COMPARE_OP_LESS_OR_EQUAL,
            CompareFunction::GREATER => VK_COMPARE_OP_GREATER,
            CompareFunction::NOT_EQUAL => VK_COMPARE_OP_NOT_EQUAL,
            CompareFunction::GREATER_OR_EQUAL => VK_COMPARE_OP_GREATER_OR_EQUAL,
            CompareFunction::ALWAYS => VK_COMPARE_OP_ALWAYS,
        };
    }

    public static function stencil(StencilOperation $operation): int
    {
        return match ($operation) {
            StencilOperation::KEEP => VK_STENCIL_OP_KEEP,
            StencilOperation::ZERO => VK_STENCIL_OP_ZERO,
            StencilOperation::REPLACE => VK_STENCIL_OP_REPLACE,
            StencilOperation::INCREMENT_CLAMP => VK_STENCIL_OP_INCREMENT_AND_CLAMP,
            StencilOperation::DECREMENT_CLAMP => VK_STENCIL_OP_DECREMENT_AND_CLAMP,
            StencilOperation::INVERT => VK_STENCIL_OP_INVERT,
            StencilOperation::INCREMENT_WRAP => VK_STENCIL_OP_INCREMENT_AND_WRAP,
            StencilOperation::DECREMENT_WRAP => VK_STENCIL_OP_DECREMENT_AND_WRAP,
        };
    }

    public static function primitive(PrimitiveKind $kind): int
    {
        return match ($kind) {
            PrimitiveKind::TRIANGLE_LIST => VK_PRIMITIVE_TOPOLOGY_TRIANGLE_LIST,
            PrimitiveKind::TRIANGLE_STRIP => VK_PRIMITIVE_TOPOLOGY_TRIANGLE_STRIP,
        };
    }

    public static function vertex(VertexFormat $format): int
    {
        return match ($format) {
            VertexFormat::FLOAT => VK_FORMAT_R32_SFLOAT,
            VertexFormat::FLOAT2 => VK_FORMAT_R32G32_SFLOAT,
            VertexFormat::FLOAT3 => VK_FORMAT_R32G32B32_SFLOAT,
            VertexFormat::FLOAT4 => VK_FORMAT_R32G32B32A32_SFLOAT,
            VertexFormat::UBYTE4_NORMALIZED => VK_FORMAT_R8G8B8A8_UNORM,
        };
    }

    public static function rate(VertexRate $rate): int
    {
        return match ($rate) {
            VertexRate::VERTEX => VK_VERTEX_INPUT_RATE_VERTEX,
            VertexRate::INSTANCE => VK_VERTEX_INPUT_RATE_INSTANCE,
        };
    }

    public static function index(IndexFormat $format): int
    {
        return match ($format) {
            IndexFormat::UINT16 => VK_INDEX_TYPE_UINT16,
            IndexFormat::UINT32 => VK_INDEX_TYPE_UINT32,
        };
    }

    public static function filter(SamplerFilter $filter): int
    {
        return match ($filter) {
            SamplerFilter::NEAREST => VK_FILTER_NEAREST,
            SamplerFilter::LINEAR => VK_FILTER_LINEAR,
        };
    }

    public static function address(SamplerAddress $address): int
    {
        return match ($address) {
            SamplerAddress::CLAMP_TO_EDGE => VK_SAMPLER_ADDRESS_MODE_CLAMP_TO_EDGE,
            SamplerAddress::REPEAT => VK_SAMPLER_ADDRESS_MODE_REPEAT,
            SamplerAddress::MIRRORED_REPEAT => VK_SAMPLER_ADDRESS_MODE_MIRRORED_REPEAT,
        };
    }
}
