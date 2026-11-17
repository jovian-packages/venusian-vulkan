<?php
/*
 * Checks that a toolkit canvas shows the vulkan engine's frames through the GPU, on Linux. TOOLKIT picks it:
 *
 * - qt: the canvas lends its widget; the engine puts a Vulkan window in it, Qt makes the surface on the
 *   engine's instance, and each frame is blitted into the swapchain and presented (QtSwapchain).
 * - gtk: the canvas lends its overlay; the engine adds a picture over it, copies each frame into a dmabuf
 *   export on the GPU, and GTK composites a texture over it (GtkPresenter).
 *
 * Nothing comes back to the CPU; the proof is read off the compositor's screen with grim (wlroots screencopy).
 * Needs ext-vulkan, the toolkit's extension (ext-qt with Vulkan; ext-gtk and ext-posi), labwc and grim. It opens
 * a window, so it runs in a private headless labwc (no physical output, not the desktop session) on wlroots'
 * pixman renderer, which composites a window's pixels unchanged (its GLES renderer blends a step at a surface's
 * edges). From an application with the toolkit's package and venusian-vulkan installed:
 *
 *   TOOLKIT=gtk tests/headless-wayland.sh /path/to/venusian-vulkan/tests/present.php
 *
 * Prints one line a check, then "ok N, failed M"; exits 1 when one fails.
 */
use Jovian\Engines\Vulkan\GtkPresenter;
use Jovian\Engines\Vulkan\QtSwapchain;
use Surface\Contracts\Graphics\DrawingContext;
use Surface\Graphics\Gfx;
use Surface\NutsAndBolts\Color;
use Surface\Toolkits\Toolkits;

$toolkit = getenv('TOOLKIT') ?: 'qt';
$presenter = ['qt' => QtSwapchain::class, 'gtk' => GtkPresenter::class][$toolkit] ?? null;
$needs = ['qt' => fn () => class_exists(QVulkanInstance::class), 'gtk' => fn () => class_exists(GdkDmabufTextureBuilder::class) && function_exists('posix_close')];
if (is_null($presenter) || ! extension_loaded('vulkan') || ! $needs[$toolkit]()) {
    fwrite(STDERR, "TOOLKIT is qt or gtk; needs ext-vulkan, and ext-qt built with Vulkan, or ext-gtk with dmabuf textures and ext-posi\n");
    exit(2);
}
if (trim((string) shell_exec('command -v grim')) === '') {
    fwrite(STDERR, "needs grim, to read the compositor's screen\n");
    exit(2);
}

[$ok, $bad] = [0, 0];
$check = function (string $what, Closure $pass) use (&$ok, &$bad): void {
    try {
        [$passed, $note] = [(bool) $pass(), ''];
    } catch (Throwable $e) {
        [$passed, $note] = [false, ' ('.get_class($e).': '.$e->getMessage().')'];
    }
    $passed ? $ok++ : $bad++;
    echo $passed ? 'ok   ' : 'FAIL ', $what, $note, "\n";
};
$session = Toolkits::bridge($toolkit)->connect();
$pump = function (float $seconds) use ($session): void {
    $until = microtime(true) + $seconds;
    do {
        $session->pump(2_000_000);
    } while (microtime(true) < $until);
};

const BACKDROP = "\x10\x18\x20";
const SQUARE = "\xff\x6b\x35";

/**
 * The screen as grim reads it.
 *
 * @return array{int, string} width, RGB rows from the top
 */
$screen = function (): array {
    $ppm = (string) shell_exec('grim -t ppm - 2>/dev/null');
    if (! preg_match('/^P6\s+(\d+)\s+(\d+)\s+255\s/', $ppm, $m)) {
        throw new RuntimeException('grim gave no screenshot');
    }

    return [(int) $m[1], substr($ppm, strlen($m[0]))];
};

/**
 * Where a run of bytes first starts on the screen, as [x, y], or null.
 *
 * @param array{int, string} $shot
 * @return array{int, int}|null
 */
$where = function (array $shot, string $run): ?array {
    [$width, $bytes] = $shot;
    for ($at = strpos($bytes, $run); $at !== false; $at = strpos($bytes, $run, $at + 1)) {
        if ($at % 3 === 0) {
            return [intdiv($at, 3) % $width, intdiv(intdiv($at, 3), $width)];
        }
    }

    return null;
};

/**
 * The $length pixels of row $y from column $x.
 *
 * @param array{int, string} $shot
 */
$row = fn (array $shot, int $x, int $y, int $length): string => substr($shot[1], ($y * $shot[0] + $x) * 3, $length * 3);

$window = Toolkits::bridge($toolkit)->open('vulkan-present-check', 320, 240);
$canvas = $window->column('root')->canvas('scene');
$canvas->fill();
$window->present();
$until = microtime(true) + 3.0;
while ($canvas->pixelSize()[1] === 0 && microtime(true) < $until) {
    $pump(0.02);
}
[$width, $height] = $canvas->pixelSize();
$engine = Gfx::engine('vulkan');
echo "{$toolkit}, gpu: ", $engine->modules()['gpu'], ", canvas {$width}x{$height} at ", $canvas->pixelScale(), "\n";

$surface = $engine->surface($canvas);
$check("the canvas is presented to on the GPU, by {$presenter}", fn () => (fn () => $this->presenter)->call($surface) instanceof $presenter);

// the square moves a step each frame: where it is on screen says which frame was shown last
$frames = 90;
$square = fn (int $i): int => 20 + 2 * $i;
for ($i = 0; $i < $frames; $i++) {
    $surface->render(fn (DrawingContext $g) => $g->clear(Color::hex('#101820'))->fillRect($square($i), 40, 40, 40, Color::hex('#ff6b35')))->present();
    $pump(1 / 120);
}
$pump(0.3);

$check("every frame is presented ({$frames})", function () use ($surface, $frames) {
    echo "     shown {$surface->shown()}\n";

    return $surface->shown() === $frames;
});
/**
 * Whether two runs of pixels are within $steps a byte: for the one pixel on each side of an edge, which a toolkit
 * that composites with GL samples a step into its neighbour (GTK's renderer does; Qt's Vulkan window and the
 * pixman compositor do not).
 */
$near = fn (string $a, string $b, int $steps = 2): bool => strlen($a) === strlen($b)
    && max(0, ...array_map(fn (int $p, int $q): int => abs($p - $q), unpack('C*', $a), unpack('C*', $b))) <= $steps;

$check("the screen shows the last frame: the square where it drew it, the canvas's background around it", function () use ($screen, $where, $row, $near, $square, $frames, $width, $height) {
    $shot = $screen();
    // the canvas's top row is all background: where it starts is where the canvas is
    $canvasAt = $where($shot, str_repeat(BACKDROP, $width));
    if (is_null($canvasAt)) {
        echo "     no row of the canvas's background on screen\n";

        return false;
    }
    // the last frame's picture, row by row: exact but for the pixel on each side of the square's edges
    $x = $square($frames - 1);
    $plain = str_repeat(BACKDROP, $width);
    $through = str_repeat(BACKDROP, $x).str_repeat(SQUARE, 40).str_repeat(BACKDROP, $width - $x - 40);
    [$exact, $edges] = [0, true];
    for ($r = 0; $r < $height; $r++) {
        [$want, $got] = [$r >= 40 && $r < 80 ? $through : $plain, $row($shot, $canvasAt[0], $canvasAt[1] + $r, $width)];
        if ($r < 39 || $r > 80) {
            $exact += $got === $want ? 1 : 0;

            continue;
        }
        // around the square: the columns either side of its edges may be a step off; the rest is exact
        [$left, $right] = [($x - 1) * 3, ($x + 41) * 3];
        $exact += substr($got, 0, $left) === substr($want, 0, $left) && substr($got, $right) === substr($want, $right) ? 1 : 0;
        $edges = $edges && $near(substr($got, $left, $right - $left), substr($want, $left, $right - $left))
            && ($r <= 40 || $r >= 79 || substr($got, $left + 6, 38 * 3) === substr($want, $left + 6, 38 * 3));
    }
    echo "     canvas at {$canvasAt[0]},{$canvasAt[1]} on screen; rows as the last frame drew them (square at {$x},40): {$exact} of {$height}, edges within 2 steps: ", $edges ? 'yes' : 'no', "\n";

    return $exact === $height && $edges;
});

$engine->release();
$check('release() takes what the engine added out of the canvas', function () use ($screen, $where, $pump) {
    $pump(0.3);

    return is_null($where($screen(), str_repeat(SQUARE, 40)));
});

echo "ok {$ok}, failed {$bad}\n";
exit($bad === 0 ? 0 : 1);
