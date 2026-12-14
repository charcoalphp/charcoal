<?php

namespace Charcoal\Tests\Model\Service;

use Charcoal\Model\Model;
use Charcoal\Model\Service\ModelFinder;
use Charcoal\Source\DatabaseSource;
use Charcoal\Tests\AbstractTestCase;
use Charcoal\Tests\CoreContainerIntegrationTrait;
use Charcoal\Tests\Mock\GenericModel;

/**
 * @covers \Charcoal\Model\Service\ModelFinder
 */
class ModelFinderTest extends AbstractTestCase
{
    use CoreContainerIntegrationTrait;

    /**
     * A temporary project folder (a `vendor/` fixture folder would be ignored by git).
     *
     * @var string
     */
    private $basePath;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/charcoal-model-finder-' . uniqid();

        $files = [
            // Project metadata
            'metadata/charcoal/model/model.json'           => '{}',
            'metadata/charcoal/model/model-interface.json' => '{}',
            'metadata/unknown/type.json'                   => '{}',
            'metadata/notes.txt'                           => '',
            // Package metadata
            'vendor/pkg/metadata/charcoal/tests/mock/generic-model.json' => '{}',
            'vendor/pkg/metadata/charcoal/model/model.json'               => '{}',
            'vendor/pkg/metadata/charcoal/source/database-source.json'    => '{}',
        ];

        foreach ($files as $file => $content) {
            $path = $this->basePath . '/' . $file;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $content);
        }
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->basePath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->basePath);
    }

    /**
     * @return ModelFinder
     */
    private function createFinder(): ModelFinder
    {
        return new ModelFinder([
            'factory'   => $this->getContainer()['model/factory'],
            'base_path' => $this->basePath,
            'paths'     => [ 'metadata/', 'vendor/pkg/metadata', 'missing' ],
        ]);
    }

    /**
     * @return void
     */
    public function testPathsSkipMissingFolders()
    {
        $this->assertSame([
            $this->basePath . '/metadata',
            $this->basePath . '/vendor/pkg/metadata',
        ], $this->createFinder()->paths());
    }

    /**
     * Listing types must not need the factory's services (shell completion runs
     * outside the project's container, where the database cannot be reached).
     *
     * @return void
     */
    public function testFactoryIsOnlyResolvedToCreateModels()
    {
        $calls  = 0;
        $finder = new ModelFinder([
            'factory'   => function () use (&$calls) {
                $calls++;
                return $this->getContainer()['model/factory'];
            },
            'base_path' => $this->basePath,
            'paths'     => [ 'metadata/', 'vendor/pkg/metadata' ],
        ]);

        $this->assertContains('charcoal/model/model', $finder->metadataTypes());
        $this->assertSame(0, $calls);

        $this->assertInstanceOf(Model::class, $finder->createModel('charcoal/model/model'));
        $this->assertInstanceOf(GenericModel::class, $finder->createModel('charcoal/tests/mock/generic-model'));
        $this->assertSame(1, $calls);
    }

    /**
     * @return void
     */
    public function testMetadataTypes()
    {
        $this->assertSame([
            'charcoal/model/model',
            'charcoal/model/model-interface',
            'charcoal/source/database-source',
            'charcoal/tests/mock/generic-model',
            'unknown/type',
        ], $this->createFinder()->metadataTypes());
    }

    /**
     * Interfaces, classes that are not models and unknown types are skipped.
     *
     * @return void
     */
    public function testModels()
    {
        $models = $this->createFinder()->models();

        $this->assertSame([ 'charcoal/model/model', 'charcoal/tests/mock/generic-model' ], array_keys($models));
        $this->assertInstanceOf(Model::class, $models['charcoal/model/model']);
        $this->assertInstanceOf(GenericModel::class, $models['charcoal/tests/mock/generic-model']);
    }

    /**
     * @return void
     */
    public function testModelsProgressIsCalledOncePerType()
    {
        $finder = $this->createFinder();
        $seen   = [];

        $finder->models(function (string $type) use (&$seen): void {
            $seen[] = $type;
        });
        $finder->models(function (string $type) use (&$seen): void {
            $seen[] = $type;
        });

        $this->assertSame($finder->metadataTypes(), $seen);
    }

    /**
     * The project's own models, and the package models whose table exists.
     *
     * @return void
     */
    public function testProjectModels()
    {
        $this->assertSame([ 'charcoal/model/model' ], array_keys($this->createFinder()->projectModels()));

        $finder = $this->createFinder();
        $finder->databaseSource($finder->createModel('charcoal/tests/mock/generic-model'))->createTable();

        $this->assertSame(
            [ 'charcoal/model/model', 'charcoal/tests/mock/generic-model' ],
            array_keys($this->createFinder()->projectModels())
        );
    }

    /**
     * @return void
     */
    public function testIsProjectType()
    {
        $finder = $this->createFinder();

        // In the project, and also in a package.
        $this->assertTrue($finder->isProjectType('charcoal/model/model'));
        $this->assertFalse($finder->isProjectType('charcoal/tests/mock/generic-model'));
        $this->assertFalse($finder->isProjectType('not/found'));
    }

    /**
     * @return void
     */
    public function testCreateModel()
    {
        $finder = $this->createFinder();

        $this->assertInstanceOf(Model::class, $finder->createModel(Model::class));
        $this->assertNull($finder->createModel('unknown/type'));
        $this->assertNull($finder->createModel(DatabaseSource::class));
    }

    /**
     * @return void
     */
    public function testDatabaseSource()
    {
        $finder = $this->createFinder();

        $model = $finder->createModel(Model::class);
        $this->assertNull($finder->databaseSource($model));
        $this->assertFalse($finder->hasDatabaseSource($model));
        // GenericModel defines its own database source.
        $this->assertSame([ 'charcoal/tests/mock/generic-model' ], array_keys($finder->databaseModels()));

        $model->setMetadata([
            'properties'     => [ 'id' => [ 'type' => 'id' ] ],
            'sources'        => [ 'default' => [ 'table' => 'finder_models' ] ],
            'default_source' => 'default',
        ]);

        $source = $finder->databaseSource($model);
        $this->assertInstanceOf(DatabaseSource::class, $source);
        $this->assertSame('finder_models', $source->table());
    }
}
