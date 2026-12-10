<?php

namespace Charcoal\Admin\Asset;

/**
 * An asset holding its content in memory.
 *
 * Adapted from {@link https://github.com/kriswallsmith/assetic Assetic} by Kris Wallsmith.
 *
 * @copyright 2010-2015 OpenSky Project Inc
 * @license   MIT, see the LICENSE file in this directory.
 */
class StringAsset implements AssetInterface
{
    private string $content;

    public function __construct(string $content)
    {
        $this->content = $content;
    }

    public function dump(): string
    {
        return $this->content;
    }

    public function leaves(): iterable
    {
        yield $this;
    }
}
