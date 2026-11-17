<?php

namespace Jovian\Engines\Vulkan;

use QSurface\SurfaceType;
use QVulkanInstance;
use QWidget;
use QWindow;
use VkSurfaceKHR;
use WeakMap;

/**
 * What the vulkan engine adds to a widget a stage lends it in Qt: a window container of its own, the
 * size of the stage's widget, holding a Vulkan window. Qt makes that window's surface on the
 * engine's own instance (adopted into a QVulkanInstance, one for each engine), on whatever platform
 * Qt runs on: Wayland, X11. The stage's own widget is left as it was; release() takes the container
 * away again.
 *
 * Qt owns the surface: it makes it when the window gets its platform window and destroys it with
 * that window. The engine never destroys it, and when Qt hands a new one (the window was made
 * again), the swapchain is made again on it.
 *
 * The widget, the window and the instance are ext-qt's. ext-qt is not a dependency of this package:
 * a surface is only made where it is loaded with Vulkan.
 */
class QtSwapchain extends VulkanSwapchain
{
    /** @var WeakMap<VKLogicalDevice, QVulkanInstance>|null Qt's adoption of each engine's instance */
    protected static ?WeakMap $instances = null;

    protected readonly QWindow $window;

    protected readonly QWidget $container;

    /** @var array{int, int} the stage widget's size the container was last given */
    protected array $placed = [0, 0];

    protected function __construct(VKLogicalDevice $device, protected readonly QWidget $stage)
    {
        parent::__construct($device);
        $this->window = new QWindow();
        $this->window->setSurfaceType(SurfaceType::VULKAN_SURFACE);
        $this->window->setVulkanInstance(self::adopted($device));
        $this->container = QWidget::createWindowContainer($this->window, $stage);
        $this->place(1.0);
        $this->container->show();
        $this->container->raise();
    }

    /**
     * A Vulkan window over $stage, presented to once Qt has made its surface.
     *
     * @internal
     *
     * @throws VulkanException When Qt cannot adopt the engine's instance.
     */
    public static function over(VKLogicalDevice $device, QWidget $stage): self
    {
        return new self($device, $stage);
    }

    /**
     * Gives up Qt's adoption of the engine's instance: before the instance is destroyed, once every
     * window on it has gone.
     *
     * @internal
     */
    public static function forget(VKLogicalDevice $device): void
    {
        if (is_null(self::$instances) || ! isset(self::$instances[$device])) {
            return;
        }
        self::$instances[$device]->destroy();
        unset(self::$instances[$device]);
    }

    /** @throws VulkanException */
    protected static function adopted(VKLogicalDevice $device): QVulkanInstance
    {
        self::$instances ??= new WeakMap;
        if (isset(self::$instances[$device])) {
            return self::$instances[$device];
        }
        self::sameLoader();
        $instance = new QVulkanInstance();
        $instance->setVkInstance($device->instance()->pointer());
        if (! $instance->create()) {
            // Qt opens the loader by name: one the dynamic linker cannot find (Homebrew's, on macOS) is named in QT_VULKAN_LIB
            throw VulkanException::because('Qt could not adopt the engine\'s Vulkan instance (VkResult '.$instance->errorCode().'): where Qt cannot find the Vulkan loader by name, set QT_VULKAN_LIB to the one ext-vulkan uses.');
        }

        return self::$instances[$device] = $instance;
    }

    /**
     * A VkInstance is valid only in the loader that made it, and Qt calls through the loader it opens itself:
     * QT_VULKAN_LIB, else the loader's default name, which on Linux is the libvulkan.so.1 ext-vulkan already has
     * loaded (the dynamic linker hands back the same library). Named, it must be that library: the one mapped
     * into this process (/proc/self/maps).
     *
     * @throws VulkanException When QT_VULKAN_LIB names another loader than ext-vulkan's.
     */
    protected static function sameLoader(): void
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
        // a bare name is looked up the way the dynamic linker would: a library of that soname already loaded is the one
        $theirs = str_contains($named, '/') ? realpath($named) : self::soname($named, array_keys($loaded));
        if ($theirs === false || ! isset($loaded[$theirs])) {
            throw VulkanException::because("QT_VULKAN_LIB names {$named}, not the Vulkan loader ext-vulkan loaded (".implode(', ', array_keys($loaded)).'): Qt could not use the engine\'s instance.');
        }
    }

    /**
     * The loaded library whose name is $name or links to it from the same folder, or false.
     *
     * @param list<string> $loaded
     */
    protected static function soname(string $name, array $loaded): string|false
    {
        foreach ($loaded as $path) {
            $beside = dirname($path).'/'.$name;
            if (realpath($beside) === $path) {
                return $path;
            }
        }

        return false;
    }

    protected function reach(): ?VkSurfaceKHR
    {
        $address = QVulkanInstance::surfaceForWindow($this->window);
        if ($address === 0) {
            return null;
        }
        if (! is_null($this->surface) && $this->surface->pointer() === $address) {
            return $this->surface;
        }

        return VkSurfaceKHR::fromPointer($address);
    }

    /** Qt sizes the window to the container and scales it itself: the container only follows the stage's size. */
    protected function place(float $scale): void
    {
        $size = [$this->stage->width(), $this->stage->height()];
        if ($size !== $this->placed) {
            $this->container->setGeometry(0, 0, $size[0], $size[1]);
            $this->placed = $size;
        }
    }

    /** The platform window goes, and Qt's surface with it; then the container, and the window it owns. */
    protected function detach(): void
    {
        $this->window->destroy();
        $this->window->setVulkanInstance(null);
        $this->container->hide();
        $this->container->deleteLater();
    }
}
