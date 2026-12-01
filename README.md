# jovian/venusian-vulkan

The `vulkan` drawing engine for Venusian Topside. It draws on a graphics card, into an image there, with no window, through ext-vulkan.

## Where it sits

```
EngineManager (Topside) → VulkanEngine (this package) → ext-vulkan → Vulkan loader → V3DV | MoltenVK
```

## Requirements

- PHP 8.4, ext-vulkan ^0.11, `venusian/topside` ^0.11.5.
- A graphics card Vulkan lists with a graphics queue. Vulkan's software device is refused by name.
- macOS: Homebrew `vulkan-loader`, `vulkan-headers`, `molten-vk`.

## Install

```
composer require jovian/venusian-vulkan
```

Provider discovered through `extra.venusian.providers`. It registers `vulkan` on `app('engines')`.

## Usage

```php
use Surface\Engines\PixelMemory;

$engine = app('engines')->driver('vulkan');
$frame = $engine->frame(320, 240);

$recorder = app('graphics.recorders')->driver();
$frame->draw($recorder->list($recorder->group()));    // clears to transparent

$memory = $frame->give(PixelMemory::class);           // the card copies its image to host memory now
// $memory->address, ->width, ->height, ->stride, ->order, ->premultiplied, ->owner
```

## What it draws

A frame clears to transparent. The engine draws no path: `draw()` refuses a list with a picture that draws something, and `supports()` answers false for every `Capability`.

## Pixels

PHP reads and writes no pixel. `give(PixelMemory::class)` has the card copy the frame's image into a buffer that stays mapped, and `PixelMemory` carries that address: four bytes a pixel in `ChannelOrder::BGRA`, colour multiplied by alpha, rows top down, stride `width × 4`. The same memory is written by each `give()` of a frame. `PixelMemory::$owner` keeps it, past the frame's `release()` too.

## Configuration

`config/vulkan.php`, published with the `vulkan-config` tag.

| Key | Default | Meaning |
|---|---|---|
| `vulkan.engine.device` | `null` | a graphics card by its `deviceName`; `null` takes the first with a graphics queue |
| `vulkan.engine.samples` | `4` | samples a pixel is drawn with; the highest count at or under it that the card has |

## Testing

See [.okf/runbooks/testing.md](.okf/runbooks/testing.md).

## Security

See [SECURITY.md](SECURITY.md).

## License

MIT.
