<?php

namespace Jovian\Rendering\Vulkan\Engine;

use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\Graphics\Group;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Graphics\SceneReader;

/**
 * Walks a draw list for a frame. The engine draws no path, so a tree whose pictures draw nothing is the only
 * tree there is nothing to leave out of: any other is refused before the frame is touched.
 *
 * @internal
 */
final class VulkanSceneReader implements SceneReader
{
    public function enter(Group $group): void {}

    public function leave(Group $group): void {}

    /** @throws EngineException */
    public function picture(Picture $picture): void
    {
        is_null($picture->bounds())
            || throw new EngineException('[vulkan] The engine draws no path: a picture of this list draws something.');
    }
}
