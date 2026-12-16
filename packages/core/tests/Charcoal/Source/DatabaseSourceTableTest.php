<?php

namespace Charcoal\Tests\Source;

use Charcoal\Model\Model;
use Charcoal\Model\Service\MetadataLoader;
use Charcoal\Source\DatabaseSource;
use Charcoal\Tests\AbstractTestCase;
use Charcoal\Tests\CoreContainerIntegrationTrait;
use Charcoal\Tests\ReflectionsTrait;

/**
 * Table creation, comparison and alteration ({@see DatabaseSource::tableDiff()}), on SQLite.
 */
class DatabaseSourceTableTest extends AbstractTestCase
{
    use CoreContainerIntegrationTrait;
    use ReflectionsTrait;

    /**
     * @param  array $properties The model's properties.
     * @return DatabaseSource
     */
    private function createSource(array $properties): DatabaseSource
    {
        $model = $this->getContainer()['model/factory']->create(Model::class);
        $model->setMetadata([
            'properties'     => $properties,
            'key'            => 'id',
            'sources'        => [ 'default' => [ 'table' => 'test_table' ] ],
            'default_source' => 'default',
        ]);

        return $model->source();
    }

    /**
     * @return array
     */
    private function baseProperties(): array
    {
        return [
            'id'   => [ 'type' => 'id' ],
            'name' => [ 'type' => 'string', 'max_length' => 100 ],
        ];
    }

    /**
     * @return void
     */
    public function testCreateTableSql()
    {
        $source = $this->createSource($this->baseProperties());

        $sql = $source->createTableSql();
        $this->assertStringStartsWith('CREATE TABLE  `test_table`', $sql);
        $this->assertStringContainsString('`name` VARCHAR(100)', $sql);

        $this->assertTrue($source->createTable());
        $this->assertTrue($source->tableExists());
    }

    /**
     * New tables list the key, then the model's own properties, then the inherited ones.
     * The merged metadata lists the inherited ones first.
     *
     * @return void
     */
    public function testCreateTableColumnOrder()
    {
        $properties = [
            'created' => [ 'type' => 'date-time' ],
            'active'  => [ 'type' => 'boolean' ],
            'name'    => [ 'type' => 'string', 'max_length' => 100 ],
            'id'      => [ 'type' => 'id' ],
        ];

        $model = $this->getContainer()['model/factory']->create(Model::class);
        $model->setMetadata([ 'properties' => $properties, 'key' => 'id' ]);

        // The model's own metadata file. "unknown" is not in the merged metadata: it is left out.
        $basePath = sys_get_temp_dir() . '/charcoal-table-order-' . uniqid();
        $file     = $basePath . '/metadata/' . $model->metadataIdent() . '.json';
        mkdir(dirname($file), 0777, true);
        file_put_contents($file, '{"properties": {"name": {}, "id": {}, "unknown": {}}}');

        $container = $this->getContainer();
        $loader    = new MetadataLoader([
            'cache'     => $container['cache'],
            'logger'    => $container['logger'],
            'base_path' => $basePath,
            'paths'     => [ 'metadata' ],
        ]);
        $own = $loader->loadOwnMetadata($model->metadataIdent());

        $this->assertSame([ 'name', 'id', 'unknown' ], array_keys($own['properties']));

        $source = new DatabaseSource([
            'logger'          => $container['logger'],
            'pdo'             => $container['database'],
            'metadata_loader' => $loader,
        ]);
        $source->setModel($model)->setTable('test_table');

        $sql = $source->createTableSql();
        unlink($file);
        for ($dir = dirname($file); $dir !== dirname($basePath); $dir = dirname($dir)) {
            rmdir($dir);
        }

        preg_match_all('/`(\w+)` [A-Z]/', $sql, $matches);
        $this->assertSame([ 'id', 'name', 'created', 'active' ], $matches[1]);

        // Without the loader: the key first, then the metadata order.
        $source = $this->createSource($properties);
        preg_match_all('/`(\w+)` [A-Z]/', $source->createTableSql(), $matches);
        $this->assertSame([ 'id', 'created', 'active', 'name' ], $matches[1]);
    }

    /**
     * @return void
     */
    public function testMissingTableHasNoDiffOrQueries()
    {
        $source = $this->createSource($this->baseProperties());

        $this->assertSame([], $source->tableDiff());
        $this->assertSame([], $source->alterTableQueries());
        $this->assertFalse($source->alterTable());
    }

    /**
     * By default, every existing column is changed, as before `tableDiff()` existed.
     *
     * @return void
     */
    public function testAlterTableQueriesChangesEveryColumnByDefault()
    {
        $this->createSource($this->baseProperties())->createTable();

        $source = $this->createSource(($this->baseProperties() + [
            'title' => [ 'type' => 'string', 'max_length' => 50 ],
        ]));

        $this->assertSame([
            'ALTER TABLE `test_table` CHANGE `id` `id` INT AUTO_INCREMENT',
            'ALTER TABLE `test_table` CHANGE `name` `name` VARCHAR(100)',
            'ALTER TABLE `test_table` ADD `title` VARCHAR(50)',
        ], $source->alterTableQueries());
    }

    /**
     * @return void
     */
    public function testDiffAndAlterMissingColumn()
    {
        $this->createSource($this->baseProperties())->createTable();

        $source = $this->createSource(($this->baseProperties() + [
            'title' => [ 'type' => 'string', 'max_length' => 50 ],
        ]));

        $titleRows = array_values(array_filter($source->tableDiff(), function (array $row) {
            return $row['column'] === 'title';
        }));
        $this->assertSame([[
            'column' => 'title',
            'aspect' => 'column',
            'old'    => null,
            'new'    => 'varchar(50)',
            'safe'   => true,
        ]], $titleRows);

        $this->assertSame(
            [ 'ALTER TABLE `test_table` ADD `title` VARCHAR(50)' ],
            $source->alterTableQueries([ 'title' ])
        );

        $this->assertTrue($source->alterTable([ 'title' ]));
        $this->assertArrayHasKey('title', $source->tableStructure());
        $this->assertSame([], array_filter($source->tableDiff(), function (array $row) {
            return $row['column'] === 'title';
        }));
    }

    /**
     * @return void
     */
    public function testDiffTypeNullAndDefault()
    {
        $db = $this->getContainer()['database'];
        $db->query(
            'CREATE TABLE `test_table` ('
            . '`id` INTEGER PRIMARY KEY, `name` TEXT NOT NULL, `code` VARCHAR(10) DEFAULT \'abc\')'
        );

        $source = $this->createSource([
            'id'   => [ 'type' => 'id' ],
            'name' => [ 'type' => 'string', 'max_length' => 100 ],
            'code' => [ 'type' => 'string', 'max_length' => 20 ],
        ]);

        $diff = [];
        foreach ($source->tableDiff() as $row) {
            $diff[$row['column'] . '.' . $row['aspect']] = $row;
        }

        $this->assertSame('text', $diff['name.type']['old']);
        $this->assertSame('varchar(100)', $diff['name.type']['new']);
        $this->assertFalse($diff['name.type']['safe']);

        $this->assertSame('false', $diff['name.null']['old']);
        $this->assertSame('true', $diff['name.null']['new']);
        $this->assertTrue($diff['name.null']['safe']);

        $this->assertTrue($diff['code.type']['safe']);
        $this->assertSame('abc', $diff['code.default']['old']);
        $this->assertNull($diff['code.default']['new']);

        // The key column is not checked for NULL.
        $this->assertArrayNotHasKey('id.null', $diff);
    }

    /**
     * @return void
     */
    public function testColumnDefinitions()
    {
        $source = $this->createSource($this->baseProperties());

        $this->assertSame([
            'id'   => '`id` INT AUTO_INCREMENT',
            'name' => '`name` VARCHAR(100)',
        ], $source->columnDefinitions());
    }

    /**
     * @dataProvider provideTypeChanges
     *
     * @param  string  $old      The current type.
     * @param  string  $new      The new type.
     * @param  boolean $expected Whether the change is safe.
     * @return void
     */
    public function testIsSafeTypeChange(string $old, string $new, bool $expected)
    {
        $source = $this->createSource($this->baseProperties());

        $normalize = function (string $type) use ($source) {
            return $this->callMethodWith($source, 'normalizeSqlType', $type);
        };

        $this->assertSame(
            $expected,
            $this->callMethodWith($source, 'isSafeTypeChange', $normalize($old), $normalize($new))
        );
    }

    /**
     * @return array
     */
    public function provideTypeChanges(): array
    {
        return [
            'text to mediumtext'      => [ 'text', 'mediumtext', true ],
            'mediumtext to text'      => [ 'mediumtext', 'text', false ],
            'longtext to text'        => [ 'longtext', 'TEXT', false ],
            'varchar larger'          => [ 'varchar(64)', 'VARCHAR(255)', true ],
            'varchar smaller'         => [ 'varchar(255)', 'varchar(72)', false ],
            'varchar to char smaller' => [ 'varchar(255)', 'char(36)', false ],
            'char to varchar'         => [ 'char(36)', 'varchar(255)', true ],
            'varchar to text'         => [ 'varchar(255)', 'text', true ],
            'varchar to tinytext'     => [ 'varchar(255)', 'tinytext', false ],
            'text to varchar'         => [ 'text', 'varchar(255)', false ],
            'int to bigint'           => [ 'int(11)', 'bigint(20)', true ],
            'int to tinyint'          => [ 'int', 'tinyint(1)', false ],
            'unsigned to signed'      => [ 'int(10) unsigned', 'int(10)', false ],
            'decimal larger'          => [ 'decimal(10,2)', 'decimal(12,2)', true ],
            'decimal fewer digits'    => [ 'decimal(10,2)', 'decimal(10,4)', false ],
            'other kind'              => [ 'varchar(255)', 'datetime', false ],
        ];
    }

    /**
     * @return void
     */
    public function testIntegerDisplayWidthIsIgnored()
    {
        $source = $this->createSource($this->baseProperties());

        $this->assertSame(
            $this->callMethodWith($source, 'normalizeSqlType', 'int unsigned'),
            $this->callMethodWith($source, 'normalizeSqlType', 'INT(10) UNSIGNED')
        );
    }

    /**
     * @return void
     */
    public function testColumnDefaultNormalization()
    {
        $source = $this->createSource($this->baseProperties());

        $this->assertNull($this->callMethodWith($source, 'normalizeColumnDefault', null));
        $this->assertNull($this->callMethodWith($source, 'normalizeColumnDefault', 'NULL'));
        $this->assertNull($this->callMethodWith($source, 'normalizeColumnDefault', ''));
        $this->assertNull($this->callMethodWith($source, 'normalizeColumnDefault', "''"));
        $this->assertSame("it's", $this->callMethodWith($source, 'normalizeColumnDefault', "'it''s'"));
        $this->assertSame('0', $this->callMethodWith($source, 'normalizeColumnDefault', '0'));
    }
}
