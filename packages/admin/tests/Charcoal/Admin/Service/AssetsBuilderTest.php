<?php

namespace Charcoal\Tests\Admin\Service;

use Charcoal\Admin\Asset\AssetCollection;
use Charcoal\Admin\Asset\StringAsset;
use Charcoal\Admin\AssetsConfig;
use Charcoal\Admin\Service\AssetsBuilder;
use Charcoal\Tests\AbstractTestCase;
use InvalidArgumentException;
use RuntimeException;

/**
 * Collections declared in the `assets` config (e.g. admin.json) become dumpable assets.
 */
class AssetsBuilderTest extends AbstractTestCase
{
    /**
     * @var string
     */
    private $dir;

    /**
     * @return void
     */
    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/charcoal-assets-' . uniqid();
        mkdir($this->dir . '/scripts', 0777, true);
        file_put_contents($this->dir . '/a.js', 'var a;');
        file_put_contents($this->dir . '/scripts/b.js', 'var b;');
        file_put_contents($this->dir . '/scripts/c.js', 'var c;');
    }

    /**
     * @return void
     */
    public function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/scripts/*'));
        array_map('unlink', glob($this->dir . '/*.js'));
        rmdir($this->dir . '/scripts');
        rmdir($this->dir);
    }

    /**
     * @param  array $collections The `assets.collections` config.
     * @return \Charcoal\Admin\Asset\AssetManager
     */
    private function build(array $collections)
    {
        $builder = new AssetsBuilder($this->dir);

        return $builder(new AssetsConfig([ 'collections' => $collections ]));
    }

    /**
     * @return void
     */
    public function testFilesResolveFromBasePath()
    {
        $assets = $this->build([ 'js' => [ 'files' => [ 'a.js', $this->dir . '/scripts/b.js' ] ] ]);

        $this->assertSame("var a;\nvar b;", $assets->get('js')->dump());
    }

    /**
     * @return void
     */
    public function testGlobsExpandToMatchingFiles()
    {
        $assets = $this->build([ 'js' => [ 'files' => [ 'scripts/*.js' ] ] ]);

        $this->assertSame("var b;\nvar c;", $assets->get('js')->dump());
    }

    /**
     * @return void
     */
    public function testReferencesPullInAnotherCollection()
    {
        $assets = $this->build([
            'vendor' => [ 'files' => [ 'a.js' ] ],
            'js'     => [ 'files' => [ '@vendor', 'scripts/b.js' ] ],
        ]);

        $this->assertSame("var a;\nvar b;", $assets->get('js')->dump());
    }

    /**
     * @return void
     */
    public function testScopedFilesAreMerged()
    {
        $assets = $this->build([
            'js' => [
                'files' => [ 'a.js' ],
                'admin' => [ 'files' => [ 'scripts/b.js', 'a.js' ] ],
            ],
        ]);

        $this->assertSame("var a;\nvar b;", $assets->get('js')->dump());
    }

    /**
     * @return void
     */
    public function testLeavesFlattenGlobsAndReferences()
    {
        $assets = $this->build([
            'vendor' => [ 'files' => [ 'scripts/*.js' ] ],
            'js'     => [ 'files' => [ '@vendor', 'a.js' ] ],
        ]);
        $assets->get('js')->add(new StringAsset('var d;'));

        $contents = [];
        foreach ($assets->get('js')->leaves() as $leaf) {
            $contents[] = $leaf->dump();
        }

        $this->assertSame([ 'var b;', 'var c;', 'var a;', 'var d;' ], $contents);
    }

    /**
     * @return void
     */
    public function testMissingFileThrowsOnDump()
    {
        $assets = $this->build([ 'js' => [ 'files' => [ 'missing.js' ] ] ]);

        $this->expectException(RuntimeException::class);
        $assets->get('js')->dump();
    }

    /**
     * @return void
     */
    public function testUnknownCollectionThrows()
    {
        $assets = $this->build([]);

        $this->assertFalse($assets->has('js'));
        $this->expectException(InvalidArgumentException::class);
        $assets->get('js');
    }

    /**
     * @return void
     */
    public function testEmptyCollectionDumpsEmptyString()
    {
        $assets = $this->build([ 'js' => [] ]);

        $this->assertInstanceOf(AssetCollection::class, $assets->get('js'));
        $this->assertSame('', $assets->get('js')->dump());
    }
}
