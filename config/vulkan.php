<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Engine
    |--------------------------------------------------------------------------
    |
    | The vulkan drawing engine, app('engines')->driver('vulkan'): it draws on
    | a graphics card, into an image there, with no window.
    |
    | Device: a graphics card, by its deviceName. Null takes the first one
    | that takes graphics commands. Vulkan's software device is refused.
    |
    | Samples: the samples each pixel is drawn with; the highest count at or
    | under this one that the card has for colour and stencil.
    |
    */

    'engine' => [
        'device' => null,
        'samples' => 4,
    ],

];
