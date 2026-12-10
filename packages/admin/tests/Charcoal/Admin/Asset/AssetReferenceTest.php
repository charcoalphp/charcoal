<?php

namespace Charcoal\Tests\Admin\Asset;

use Charcoal\Admin\Asset\AssetCollection;
use Charcoal\Admin\Asset\AssetManager;
use Charcoal\Admin\Asset\AssetReference;
use Charcoal\Admin\Asset\StringAsset;
use Charcoal\Tests\AbstractTestCase;
use InvalidArgumentException;

class AssetReferenceTest extends AbstractTestCase
{
    public function testTargetIsLookedUpWhenFirstUsed()
    {
        $assets    = new AssetManager();
        $reference = new AssetReference($assets, 'vendor');

        $assets->set('vendor', new AssetCollection([ new StringAsset('var a;') ]));

        $this->assertSame('var a;', $reference->dump());
    }

    public function testTargetIsResolvedOnce()
    {
        $assets    = new AssetManager();
        $reference = new AssetReference($assets, 'vendor');
        $assets->set('vendor', new StringAsset('var a;'));
        $reference->dump();

        $assets->set('vendor', new StringAsset('var b;'));

        $this->assertSame('var a;', $reference->dump());
    }

    public function testAssetsAddedToTheTargetAreSeen()
    {
        $assets = new AssetManager();
        $vendor = new AssetCollection();
        $assets->set('vendor', $vendor);
        $reference = new AssetReference($assets, 'vendor');
        $reference->dump();

        $vendor->add(new StringAsset('var a;'));

        $this->assertSame('var a;', $reference->dump());
    }

    public function testUnknownTargetThrows()
    {
        $reference = new AssetReference(new AssetManager(), 'missing');

        $this->expectException(InvalidArgumentException::class);
        $reference->dump();
    }
}
