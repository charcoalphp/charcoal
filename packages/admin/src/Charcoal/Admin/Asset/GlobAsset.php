<?php

namespace Charcoal\Admin\Asset;

/**
 * A collection of the files matching a glob pattern, resolved when dumped.
 *
 * Adapted from {@link https://github.com/kriswallsmith/assetic Assetic} by Kris Wallsmith.
 *
 * @copyright 2010-2015 OpenSky Project Inc
 * @license   MIT, see the LICENSE file in this directory.
 */
class GlobAsset extends AssetCollection
{
    private string $pattern;

    public function __construct(string $pattern)
    {
        parent::__construct();

        $this->pattern = $pattern;
    }

    public function leaves(): iterable
    {
        $paths = glob($this->pattern);
        if ($paths === false) {
            return;
        }

        foreach ($paths as $path) {
            if (is_file($path)) {
                yield new FileAsset($path);
            }
        }
    }
}
