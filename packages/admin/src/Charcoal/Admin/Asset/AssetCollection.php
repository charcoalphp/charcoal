<?php

namespace Charcoal\Admin\Asset;

/**
 * An ordered list of assets, dumped one after the other.
 *
 * Adapted from {@link https://github.com/kriswallsmith/assetic Assetic} by Kris Wallsmith.
 *
 * @copyright 2010-2015 OpenSky Project Inc
 * @license   MIT, see the LICENSE file in this directory.
 */
class AssetCollection implements AssetInterface
{
    /** @var AssetInterface[] */
    private array $assets = [];

    /**
     * @param AssetInterface[] $assets The initial assets.
     */
    public function __construct(array $assets = [])
    {
        foreach ($assets as $asset) {
            $this->add($asset);
        }
    }

    public function add(AssetInterface $asset): void
    {
        $this->assets[] = $asset;
    }

    /**
     * Concatenate the content of every leaf, separated by a line break.
     */
    public function dump(): string
    {
        $parts = [];
        foreach ($this->leaves() as $asset) {
            $parts[] = $asset->dump();
        }

        return implode("\n", $parts);
    }

    public function leaves(): iterable
    {
        foreach ($this->assets as $asset) {
            yield from $asset->leaves();
        }
    }
}
