<?php

namespace Jovian\Rendering\Vulkan\Presenters;

use Jovian\Rendering\Vulkan\Graphics\VulkanDevice;
use QEvent;
use QEventFilter;
use QObject;
use Qt;
use QSizePolicy\Policy;
use QSurface\SurfaceType;
use QWidget;
use QWindow;
use Surface\Contracts\Graphics\GraphicsException;
use VkSurfaceKHR;
use WeakReference;

/**
 * What the vulkan engine adds to a Qt widget a stage lends it: a window container of its own over the widget,
 * holding a Vulkan window. Qt makes that window's surface on the engine's own instance, adopted into a
 * QVulkanInstance, on whatever platform Qt runs on (X11, Wayland, macOS). The widget is otherwise left as it
 * was; release() takes the container away again.
 *
 * Qt owns the surface: it makes it when the window gets its platform window and destroys it with that window.
 * The engine never destroys it. Vulkan wants a swapchain gone before its surface, so the swapchain goes first
 * whenever Qt may take the surface away: when the container is hidden (its Hide event comes before the
 * container hides the window, and Qt's Wayland platform destroys a hidden window's surface with no event to
 * the window first, measured on Qt 6 on the Pi), when the window stops being exposed, and when Qt says the
 * surface is about to change (QEvent::PlatformSurface). The next frame shown makes one again on whatever
 * surface Qt has then.
 *
 * @internal
 */
final class QtSwapchain extends Swapchain
{
    private readonly QWindow $window;

    private readonly QWidget $container;

    private readonly QEventFilter $surfaceWatch;

    /** @var array{int, int} the widget's size the container was last given */
    private array $placed = [0, 0];

    /** @throws GraphicsException */
    public function __construct(VulkanDevice $device, private readonly QWidget $widget, QtAdoption $adoption)
    {
        parent::__construct($device);
        $this->window = new QWindow();
        $this->window->setSurfaceType(SurfaceType::VULKAN_SURFACE);
        $this->window->setVulkanInstance($adoption->instance);
        $self = WeakReference::create($this);
        $window = $this->window;
        $this->surfaceWatch = new QEventFilter(static function (QObject $watched, QEvent $event) use ($self, $window): bool {
            $type = $event->type();
            if (in_array($type, [QEvent\Type::PLATFORM_SURFACE, QEvent\Type::HIDE], true) || ($type === QEvent\Type::EXPOSE && ! $window->isExposed())) {
                $self->get()?->surfaceChanging();
            }

            return false;
        });
        $this->window->installEventFilter($this->surfaceWatch);
        $this->container = QWidget::createWindowContainer($this->window, $widget);
        // the container is the only native widget the presenter makes: Qt would make its ancestors native too,
        // which changes the stage, and a native ancestor left from an earlier page stops being exposed on
        // Wayland (no frame callbacks once it no longer draws), taking every window under it with it
        // (measured on the Pi: a canvas after the kitchen sink never exposed)
        $this->container->setAttribute(Qt\WidgetAttribute::DONT_CREATE_NATIVE_ANCESTORS, true);
        $this->container->installEventFilter($this->surfaceWatch);
        $this->container->setSizePolicy(Policy::IGNORED, Policy::IGNORED);
        $this->place();
        $this->container->show();
        $this->container->raise();
    }

    /**
     * The window stopped being exposed, or Qt is about to make or destroy its surface: the swapchain goes now,
     * while the surface is still there.
     *
     * @internal
     */
    public function surfaceChanging(): void
    {
        $this->drop();
        $this->surface = null;
    }

    /** Nothing while the window is not exposed: Qt may be about to destroy, or have destroyed, its surface. */
    protected function reach(): ?VkSurfaceKHR
    {
        if (! $this->window->isExposed()) {
            return null;
        }
        $address = \QVulkanInstance::surfaceForWindow($this->window);
        if ($address === 0) {
            return null;
        }
        if (! is_null($this->surface) && $this->surface->pointer() === $address) {
            return $this->surface;
        }

        return VkSurfaceKHR::fromPointer($address);
    }

    /** Qt sizes the window to the container and scales it: the container only follows the widget's size. */
    protected function place(): void
    {
        $size = [$this->widget->width(), $this->widget->height()];
        if ($size !== $this->placed) {
            $this->container->setGeometry(0, 0, $size[0], $size[1]);
            $this->placed = $size;
        }
    }

    /** The platform window goes, and Qt's surface with it; then the container, and the window it owns. */
    protected function detach(): void
    {
        $this->window->removeEventFilter($this->surfaceWatch);
        $this->container->removeEventFilter($this->surfaceWatch);
        $this->window->destroy();
        $this->window->setVulkanInstance(null);
        $this->container->hide();
        $this->container->deleteLater();
    }
}
