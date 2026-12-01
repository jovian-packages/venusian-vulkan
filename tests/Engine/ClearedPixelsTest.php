<?php

declare(strict_types=1);

use Surface\Engines\PixelMemory;

it('gives transparent pixels from a frame never drawn', function (): void {
    $memory = app('engines')->driver('vulkan')->frame(33, 17)->give(PixelMemory::class);

    expect([at($memory, 0, 0), at($memory, 16, 8), at($memory, 32, 16)])->toBe(array_fill(0, 3, [0, 0, 0, 0]));
});

it('clears the frame to transparent when it draws an empty list', function (string $recorder): void {
    $frame = app('engines')->driver('vulkan')->frame(33, 17);
    $frame->draw(emptyList($recorder));
    $memory = $frame->give(PixelMemory::class);

    expect([at($memory, 0, 0), at($memory, 16, 8), at($memory, 32, 16)])->toBe(array_fill(0, 3, [0, 0, 0, 0]));
})->with(['php', 'c']);
