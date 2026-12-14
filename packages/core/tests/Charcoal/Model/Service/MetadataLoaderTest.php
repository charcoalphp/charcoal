<?php

namespace Charcoal\Tests\Service;

// From 'charcoal-core'
use Charcoal\Model\Service\MetadataLoader;
use Charcoal\Tests\AbstractTestCase;

/**
 *
 */
class MetadataLoaderTest extends AbstractTestCase
{
    use \Charcoal\Tests\CoreContainerIntegrationTrait;

    /**
     * @var MetadataLoader
     */
    public $obj;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $container = $this->getContainer();

        $this->obj = new MetadataLoader([
            'logger'    => $container['logger'],
            'cache'     => $container['cache'],
            'base_path' => __DIR__,
            'paths'     => [ 'metadata' ]
        ]);
    }

    /**
     * @return void
     */
    public function testLoadData()
    {
        $this->assertInstanceOf(MetadataLoader::class, $this->obj);
        //$ret = $this->obj->load('test', $this->);
    }

    /**
     * @covers \Charcoal\Model\Service\MetadataLoader::metadataFiles
     * @return void
     */
    public function testMetadataFiles()
    {
        $basePath = sys_get_temp_dir() . '/charcoal-metadata-files-' . uniqid();
        foreach ([ 'project', 'package' ] as $dir) {
            mkdir($basePath . '/' . $dir . '/foo', 0777, true);
            file_put_contents($basePath . '/' . $dir . '/foo/bar.json', '{}');
        }

        $container = $this->getContainer();
        $loader    = new MetadataLoader([
            'logger'    => $container['logger'],
            'cache'     => $container['cache'],
            'base_path' => $basePath,
            'paths'     => [ 'project', 'package' ],
        ]);

        try {
            // The last path is merged first, so the project file comes last.
            $files = $loader->metadataFiles('foo/bar');
            $this->assertSame([ 'foo/bar', 'foo/bar' ], array_column($files, 'key'));
            $this->assertSame([
                realpath($basePath . '/package/foo/bar.json'),
                realpath($basePath . '/project/foo/bar.json'),
            ], array_map('realpath', array_column($files, 'file')));
            $this->assertSame([], $loader->metadataFiles('foo/missing'));
        } finally {
            foreach ([ 'project', 'package' ] as $dir) {
                unlink($basePath . '/' . $dir . '/foo/bar.json');
                rmdir($basePath . '/' . $dir . '/foo');
                rmdir($basePath . '/' . $dir);
            }
            rmdir($basePath);
        }
    }
}
