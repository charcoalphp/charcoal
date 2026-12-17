<?php

namespace Charcoal\Admin\Asset;

use InvalidArgumentException;

/**
 * Named assets, such as the `css`, `js` and `module` collections.
 *
 * Adapted from {@link https://github.com/kriswallsmith/assetic Assetic} by Kris Wallsmith.
 *
 * @copyright 2010-2015 OpenSky Project Inc
 * @license   MIT, see the LICENSE file in this directory.
 */
class AssetManager
{
    /** @var AssetInterface[] */
    private array $assets = [];

    public function set(string $name, AssetInterface $asset): void
    {
        $this->assets[$name] = $asset;
    }

    /**
     * @throws InvalidArgumentException If there is no asset with that name.
     */
    public function get(string $name): AssetInterface
    {
        if (!isset($this->assets[$name])) {
            throw new InvalidArgumentException(sprintf('There is no "%s" asset.', $name));
        }

        return $this->assets[$name];
    }

    public function has(string $name): bool
    {
        return isset($this->assets[$name]);
    }
}
