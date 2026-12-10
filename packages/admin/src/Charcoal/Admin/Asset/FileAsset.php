<?php

namespace Charcoal\Admin\Asset;

use RuntimeException;

/**
 * An asset read from a file when dumped.
 *
 * Adapted from {@link https://github.com/kriswallsmith/assetic Assetic} by Kris Wallsmith.
 *
 * @copyright 2010-2015 OpenSky Project Inc
 * @license   MIT, see the LICENSE file in this directory.
 */
class FileAsset implements AssetInterface
{
    private string $path;

    public function __construct(string $path)
    {
        $this->path = $path;
    }

    /**
     * @throws RuntimeException If the file does not exist or can not be read.
     */
    public function dump(): string
    {
        if (!is_file($this->path)) {
            throw new RuntimeException(sprintf('The source file "%s" does not exist.', $this->path));
        }

        $content = file_get_contents($this->path);
        if ($content === false) {
            throw new RuntimeException(sprintf('The source file "%s" can not be read.', $this->path));
        }

        return $content;
    }

    public function leaves(): iterable
    {
        yield $this;
    }
}
