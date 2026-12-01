<?php

declare(strict_types=1);

use Jovian\Rendering\Vulkan\Engine\VulkanDevice;
use Jovian\Rendering\Vulkan\Engine\VulkanEngine;
use Surface\Contracts\Engines\ChannelOrder;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\Graphics\Painter;
use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\Color;

/** A device as VulkanDevice::choose() reads it. */
function listedDevice(string $name, int $type, ?int $family = 0): array
{
    return ['name' => $name, 'type' => $type, 'family' => $family];
}

it('is registered as vulkan', function (): void {
    expect(app('engines')->driver('vulkan'))->toBeInstanceOf(VulkanEngine::class);
});

it('draws on a graphics card', function (): void {
    $device = app('engines')->driver('vulkan')->device();
    vkGetPhysicalDeviceProperties($device->physical, $properties);

    expect($properties->deviceType)->not->toBe(VK_PHYSICAL_DEVICE_TYPE_CPU)
        ->and($device->name)->toBe($properties->deviceName);
});

it('passes over the software device and takes the graphics card', function (): void {
    $listed = [
        listedDevice('llvmpipe', VK_PHYSICAL_DEVICE_TYPE_CPU),
        listedDevice('No Graphics Queue', VK_PHYSICAL_DEVICE_TYPE_DISCRETE_GPU, null),
        listedDevice('A Card', VK_PHYSICAL_DEVICE_TYPE_INTEGRATED_GPU),
    ];

    expect(VulkanDevice::choose($listed, null))->toBe(2)
        ->and(VulkanDevice::choose($listed, 'A Card'))->toBe(2);
});

it('refuses the software device by name', function (?string $named, string $message): void {
    $listed = [listedDevice('llvmpipe (LLVM 19.1.7, 128 bits)', VK_PHYSICAL_DEVICE_TYPE_CPU)];

    expect(fn () => VulkanDevice::choose($listed, $named))->toThrow(EngineException::class, $message);
})->with([
    'when it is all there is' => [null, 'refuses the software device llvmpipe (LLVM 19.1.7, 128 bits).'],
    'when config names it' => ['llvmpipe (LLVM 19.1.7, 128 bits)', "llvmpipe (LLVM 19.1.7, 128 bits) is Vulkan's software device"],
]);

it('refuses a name Vulkan does not list', function (): void {
    config(['vulkan.engine.device' => 'No Such Card']);

    expect(fn () => app('engines')->driver('vulkan'))->toThrow(EngineException::class, 'no device named No Such Card');
});

it('makes a frame of the size asked for', function (): void {
    $frame = app('engines')->driver('vulkan')->frame(96, 40, 2.0);

    expect($frame->size())->toBe([96, 40])
        ->and($frame->scale())->toBe(2.0)
        ->and($frame->gives())->toBe([PixelMemory::class]);
});

it('refuses a size or a scale no frame can have', function (int $width, int $height, float $scale): void {
    expect(fn () => app('engines')->driver('vulkan')->frame($width, $height, $scale))->toThrow(EngineException::class);
})->with([[0, 4, 1.0], [4, -1, 1.0], [1_000_000, 4, 1.0], [4, 4, 0.0], [4, 4, INF]]);

it('draws an empty list and gives the frame as pixel memory', function (string $recorder): void {
    $frame = app('engines')->driver('vulkan')->frame(33, 17);

    expect($frame->draw(emptyList($recorder)))->toBe([]);

    $memory = $frame->give(PixelMemory::class);
    expect($memory->address)->toBeGreaterThan(0)
        ->and([$memory->width, $memory->height, $memory->stride])->toBe([33, 17, 132])
        ->and($memory->order)->toBe(ChannelOrder::BGRA)
        ->and($memory->premultiplied)->toBeTrue()
        ->and($frame->give(PixelMemory::class)->address)->toBe($memory->address);
})->with(['php', 'c']);

it('refuses a picture that draws something, since it draws no path', function (string $driver): void {
    $recorder = app('graphics.recorders')->driver($driver);
    $root = $recorder->group();
    $root->add($recorder->record(fn (Painter $painter) => $painter->fill(
        $painter->path()->moveTo(0, 0)->lineTo(4, 0)->lineTo(4, 4)->close(),
        new Color(1.0, 0.0, 0.0),
    )));
    $frame = app('engines')->driver('vulkan')->frame(8, 8);

    expect(fn () => $frame->draw($recorder->list($root)))->toThrow(EngineException::class, 'draws no path');
})->with(['php', 'c']);

it('refuses a form it does not give', function (): void {
    expect(fn () => app('engines')->driver('vulkan')->frame(4, 4)->give(stdClass::class))
        ->toThrow(EngineException::class, 'It gives: '.PixelMemory::class);
});

it('draws and gives nothing once released, and leaves the pixel memory given with its owner', function (): void {
    $frame = app('engines')->driver('vulkan')->frame(4, 4);
    $memory = $frame->give(PixelMemory::class);
    $frame->release();
    $frame->release();

    expect(fn () => $frame->draw(emptyList('php')))->toThrow(EngineException::class, 'released')
        ->and(fn () => $frame->give(PixelMemory::class))->toThrow(EngineException::class, 'released')
        ->and($memory->owner->address)->toBe($memory->address);
});
