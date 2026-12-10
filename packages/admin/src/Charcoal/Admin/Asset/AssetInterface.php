<?php

namespace Charcoal\Admin\Asset;

/**
 * A piece of CSS or JS content that can be dumped as a string.
 *
 * Adapted from {@link https://github.com/kriswallsmith/assetic Assetic} by Kris Wallsmith.
 *
 * @copyright 2010-2015 OpenSky Project Inc
 * @license   MIT, see the LICENSE file in this directory.
 */
interface AssetInterface
{
    public function dump(): string;

    /**
     * The individual assets this asset is made of, flattened.
     *
     * A single asset yields itself. Collections, globs and references yield their members.
     *
     * @return iterable<AssetInterface>
     */
    public function leaves(): iterable;
}
