<?php

namespace Charcoal\Admin\Asset;

/**
 * An asset standing for another asset of the manager, resolved when dumped.
 *
 * Adapted from {@link https://github.com/kriswallsmith/assetic Assetic} by Kris Wallsmith.
 *
 * @copyright 2010-2015 OpenSky Project Inc
 * @license   MIT, see the LICENSE file in this directory.
 */
class AssetReference implements AssetInterface
{
    private AssetManager $manager;

    private string $name;

    private ?AssetInterface $asset = null;

    public function __construct(AssetManager $manager, string $name)
    {
        $this->manager = $manager;
        $this->name    = $name;
    }

    public function dump(): string
    {
        return $this->resolve()->dump();
    }

    public function leaves(): iterable
    {
        yield from $this->resolve()->leaves();
    }

    /**
     * Look the referenced asset up on first use, then keep it.
     */
    private function resolve(): AssetInterface
    {
        return $this->asset ??= $this->manager->get($this->name);
    }
}
