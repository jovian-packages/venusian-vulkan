<?php

namespace Jovian\Rendering\Vulkan\Presenters;

use Jovian\Rendering\Vulkan\Graphics\VulkanDevice;
use QVulkanInstance;
use Surface\Contracts\Graphics\GraphicsException;

/**
 * Qt's adoption of one engine's Vulkan instance: a QVulkanInstance over the engine's VkInstance, so Qt makes its
 * windows' surfaces on it. Given up before the engine destroys its instance, once every window on it has gone:
 * the engine releases what was made on it last made first, and this is made before any of its windows.
 *
 * @internal
 */
final class QtAdoption
{
    public readonly QVulkanInstance $instance;

    private bool $released = false;

    /** @throws GraphicsException When Qt cannot adopt the instance. */
    public function __construct(VulkanDevice $device)
    {
        self::sameLoader();
        $instance = new QVulkanInstance();
        $instance->setVkInstance($device->instance->pointer());
        if (! $instance->create()) {
            // Qt opens the loader by name: one the dynamic linker cannot find by name (Homebrew's, on macOS) is named in QT_VULKAN_LIB
            throw new GraphicsException('[vulkan] Qt could not adopt the engine\'s Vulkan instance (VkResult '.$instance->errorCode().'): where Qt cannot find the Vulkan loader by name, name the one ext-vulkan uses in vulkan.backend.graphics.loader (VULKAN_LOADER) or QT_VULKAN_LIB.');
        }
        $this->instance = $instance;
        $device->made($this);
    }

    public function release(): void
    {
        if (! $this->released) {
            $this->released = true;
            $this->instance->destroy();
        }
    }

    /**
     * A VkInstance is valid only in the loader that made it, and Qt calls through the loader it opens itself:
     * QT_VULKAN_LIB, else the loader's default name. On Linux the default is the libvulkan.so.1 ext-vulkan has
     * loaded already. Named, it must be that one: the one mapped into this process (/proc/self/maps).
     *
     * @throws GraphicsException When QT_VULKAN_LIB names another loader than ext-vulkan's.
     */
    private static function sameLoader(): void
    {
        $named = getenv('QT_VULKAN_LIB');
        if ($named === false || $named === '' || PHP_OS_FAMILY !== 'Linux') {
            return;
        }
        $loaded = [];
        foreach (file('/proc/self/maps', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $path = strstr($line, '/');
            if ($path !== false && str_contains(basename($path), 'libvulkan.so')) {
                $loaded[(string) realpath($path)] = true;
            }
        }
        $theirs = str_contains($named, '/') ? realpath($named) : self::soname($named, array_keys($loaded));
        if ($theirs === false || ! isset($loaded[$theirs])) {
            throw new GraphicsException("[vulkan] QT_VULKAN_LIB names {$named}, not the Vulkan loader ext-vulkan loaded (".implode(', ', array_keys($loaded)).'): Qt could not use the engine\'s instance.');
        }
    }

    /** @param list<string> $loaded */
    private static function soname(string $name, array $loaded): string|false
    {
        foreach ($loaded as $path) {
            if (realpath(dirname($path).'/'.$name) === $path) {
                return $path;
            }
        }

        return false;
    }
}
