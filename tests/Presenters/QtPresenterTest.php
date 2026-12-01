<?php

declare(strict_types=1);

use Jovian\Rendering\Vulkan\Presenters\QtPresenter;
use Surface\Contracts\Graphics\Canvas;
use Surface\NutsAndBolts\Color;
use Surface\Toolkits\Toolkits;

require_once __DIR__.'/../Support/ReadBack.php';

/*
 * The vulkan engine on a Qt canvas, in a window opened and never shown, so nothing is put on screen. The
 * presenter adds a window container to the canvas's widget and takes it away again.
 */

/** @return list<int> the canvas widget's children, by address */
function qtChildren(QWidget $widget): array
{
    return array_map(fn (QObject $child): int => $child->pointer(), $widget->children());
}

it('is the presenter gfx.presenters picks for the vulkan engine on a Qt canvas', function (): void {
    $engine = vulkanEngine();
    config(['main.presentation.toolkit.driver' => 'qt']);
    $window = Toolkits::window()->open('present', 300, 200);
    try {
        $canvas = $window->column('m')->canvas('view');
        expect(app('gfx.presenters')->for($engine, $canvas))->toBeInstanceOf(QtPresenter::class);
    } finally {
        Toolkits::window()->closeAll();
    }
});

it('adds its container to the canvas, draws and presents, and takes the container away on release', function (): void {
    $engine = vulkanEngine();
    config(['main.presentation.toolkit.driver' => 'qt']);
    $window = Toolkits::window()->open('present', 300, 200);
    try {
        $canvas = $window->column('m')->canvas('view');
        $before = qtChildren($canvas->native());
        $surface = $engine->surface($canvas);
        $during = qtChildren($canvas->native());
        $surface->draw(fn (Canvas $g) => $g->fillRect(0, 0, 10, 10, Color::rgb(255, 0, 0)))->present();
        $surface->release();
        // deleteLater: Qt deletes the container on its next turn of the event loop
        QCoreApplication::processEvents();
        QCoreApplication::sendPostedEvents(null, QEvent\Type::DEFERRED_DELETE->value);

        expect(count($during))->toBe(count($before) + 1)
            ->and(qtChildren($canvas->native()))->toBe($before)
            ->and($window->native()->isVisible())->toBeFalse();
    } finally {
        Toolkits::window()->closeAll();
    }
});
