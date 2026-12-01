<?php

namespace Jovian\Rendering\Vulkan\Engine;

use WeakReference;
use Surface\Contracts\Engines\Engine;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Engines\EngineException;

/**
 * Vulkan as a drawing engine on a graphics card: one VulkanDevice, and frames that are images on it. No window.
 */
final class VulkanEngine implements Engine
{
    private readonly VulkanDevice $device;

    /** @var array<int, VulkanFrame> the frames made and not released, by object id */
    private array $frames = [];

    /**
     * @param ?string $device  the graphics card's deviceName; null takes the first that takes graphics
     * @param int     $samples samples a pixel is drawn with; the highest count at or under it that the card has
     *
     * @throws EngineException When Vulkan lists no such graphics card, or the one named is its software device.
     */
    public function __construct(
        ?string $device = null,
        int $samples = 4
    ) {
        $this->validateInstallation();

        $this->device = new VulkanDevice($device, $samples);
    }

    /** No capability is drawn: the engine draws no path. */
    public function supports(Capability $capability): bool
    {
        return false;
    }

    /**
     * A transparent image of $width by $height pixels. $scale is kept and given back by the frame.
     *
     * @throws EngineException When the size or the scale is not one a frame can have.
     */
    public function frame(int $width, int $height, float $scale = 1.0): VulkanFrame
    {
        $largest = $this->device->largestSide;
        if ($width < 1 || $height < 1 || $width > $largest || $height > $largest) {
            throw new EngineException("[vulkan] A frame is 1 to {$largest} pixels a side on {$this->device->name}; asked for {$width} x {$height}.");
        }
        if (! is_finite($scale) || $scale <= 0.0) {
            throw new EngineException('[vulkan] A frame\'s scale is a finite number above 0.');
        }
        $engine = WeakReference::create($this);
        $frame = new VulkanFrame($this->device, $width, $height, $scale, static function (VulkanFrame $released) use ($engine): void {
            $engine->get()?->forget($released);
        });

        return $this->frames[spl_object_id($frame)] = $frame;
    }

    /** The card the engine draws on. */
    public function device(): VulkanDevice
    {
        return $this->device;
    }

    private function forget(VulkanFrame $frame): void
    {
        unset($this->frames[spl_object_id($frame)]);
    }

    protected function validateInstallation(): void
    {
        if(! extension_loaded('vulkan'))
        {
            throw new EngineException("Missing ext-vulkan: install it using 'pie install php-io-extensions/vulkan'");
        }
    }
}
