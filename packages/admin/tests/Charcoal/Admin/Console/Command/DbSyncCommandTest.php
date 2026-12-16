<?php

namespace Charcoal\Tests\Admin\Console\Command;

use Charcoal\Admin\Console\Command\DbInstallCommand;
use Charcoal\Admin\Console\Command\DbSyncCommand;
use Charcoal\Admin\Console\Command\ModelListCommand;
use Charcoal\App\Console\Command\AbstractCommand;
use Charcoal\Model\Service\ModelFinder;
use Charcoal\Tests\AbstractTestCase;
use Charcoal\Tests\Admin\ContainerProvider;
use Charcoal\Tests\Admin\Mock\SortableModel;
use Pimple\Container;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests `db:sync`, `db:install` and `model:list` on SQLite, with a mock model
 * whose metadata file is in a temporary project.
 *
 * @covers \Charcoal\Admin\Console\Command\DbSyncCommand
 * @covers \Charcoal\Admin\Console\Command\DbInstallCommand
 * @covers \Charcoal\Admin\Console\Command\ModelListCommand
 */
class DbSyncCommandTest extends AbstractTestCase
{
    private const TYPE  = 'charcoal/tests/admin/mock/sortable-model';
    private const TABLE = 'charcoal_admin_sortable_models';

    /**
     * @var string
     */
    private $basePath;

    /**
     * @var Container
     */
    private $container;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/charcoal-db-sync-' . uniqid();
        mkdir($this->basePath);

        $container = new Container();
        $provider  = new ContainerProvider();
        $provider->registerBaseServices($container);
        $provider->registerViewServiceProvider($container);
        $provider->registerModelServiceProvider($container);
        $provider->registerTranslatorServiceProvider($container);

        $this->container = $container;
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
     * Add the mock model's metadata file, in the project or in a package.
     *
     * @param  string $folder `metadata` or `vendor/pkg/metadata`.
     * @return void
     */
    private function addMetadata(string $folder = 'metadata'): void
    {
        $file = $this->basePath . '/' . $folder . '/' . self::TYPE . '.json';
        mkdir(dirname($file), 0777, true);
        file_put_contents($file, '{}');

        $basePath = $this->basePath;
        $this->container['model/finder'] = function (Container $container) use ($basePath) {
            return new ModelFinder([
                'factory'   => $container['model/factory'],
                'base_path' => $basePath,
                'paths'     => [ 'metadata', 'vendor/pkg/metadata' ],
            ]);
        };
    }

    /**
     * @param  AbstractCommand $command   The command.
     * @param  array           $input     The command input.
     * @param  integer         $verbosity The output verbosity.
     * @return CommandTester
     */
    private function runCommand(
        AbstractCommand $command,
        array $input = [],
        int $verbosity = OutputInterface::VERBOSITY_NORMAL
    ): CommandTester {
        $command->setContainer($this->container);

        $tester = new CommandTester($command);
        $tester->execute($input, [ 'verbosity' => $verbosity ]);

        return $tester;
    }

    /**
     * @return array<string, string> Column name => type.
     */
    private function columns(): array
    {
        $columns = [];
        foreach ($this->container['database']->query(sprintf('PRAGMA table_info("%s")', self::TABLE)) as $col) {
            $columns[$col['name']] = $col['type'];
        }

        return $columns;
    }

    /**
     * @return void
     */
    public function testCreatesMissingTable()
    {
        $this->addMetadata();

        $tester = $this->runCommand(new DbSyncCommand());

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString(
            'Create table ' . self::TABLE . ' (' . self::TYPE . ')',
            $tester->getDisplay()
        );
        $this->assertStringContainsString('Created: 1 table', $tester->getDisplay());
        $this->assertArrayHasKey('position', $this->columns());

        $tester = $this->runCommand(new DbSyncCommand(), [], OutputInterface::VERBOSITY_VERBOSE);
        $this->assertStringContainsString('Up to date: table ' . self::TABLE, $tester->getDisplay());
        $this->assertStringContainsString('unchanged: 1 table', $tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testDryRunChangesNothing()
    {
        $this->addMetadata();

        $tester = $this->runCommand(new DbSyncCommand(), [ '--dry-run' => true, '--sql' => true ]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Dry run', $tester->getDisplay());
        $this->assertStringContainsString('CREATE TABLE  `' . self::TABLE . '`', $tester->getDisplay());
        $this->assertStringContainsString('To create: 1 table', $tester->getDisplay());
        $this->assertSame([], $this->columns());
    }

    /**
     * @return void
     */
    public function testPackageTablesAreOnlyCreatedWhenNamed()
    {
        $this->addMetadata('vendor/pkg/metadata');

        $tester = $this->runCommand(new DbSyncCommand());
        $this->assertStringContainsString('not created: 1 table', $tester->getDisplay());
        $this->assertSame([], $this->columns());

        $tester = $this->runCommand(new DbSyncCommand(), [ 'types' => [ self::TYPE ] ]);
        $this->assertStringContainsString('Created: 1 table', $tester->getDisplay());
        $this->assertNotSame([], $this->columns());
    }

    /**
     * Missing columns are added; changes that can lose data are skipped without --force.
     *
     * @return void
     */
    public function testUpdateAddsColumnsAndSkipsUnsafeChanges()
    {
        $this->addMetadata();
        $this->container['database']->query(sprintf('CREATE TABLE `%s` (`id` TEXT PRIMARY KEY)', self::TABLE));

        $tester = $this->runCommand(new DbSyncCommand(), [ '--sql' => true ]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Update table ' . self::TABLE, $display);
        $this->assertMatchesRegularExpression('/position\s*\|\s*missing/', $display);
        $this->assertMatchesRegularExpression('/id\s*\|\s*type\s*\|\s*text\s*\|.*skipped: can lose data/', $display);
        $this->assertStringContainsString('ALTER TABLE `' . self::TABLE . '` ADD `position`', $display);
        $this->assertStringNotContainsString('CHANGE `id`', $display);

        $columns = $this->columns();
        $this->assertArrayHasKey('position', $columns);
        $this->assertSame('TEXT', $columns['id']);

        // Only the skipped change is left.
        $tester = $this->runCommand(new DbSyncCommand());
        $this->assertStringContainsString('Not updated table ' . self::TABLE, $tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testCreateOnlyLeavesExistingTables()
    {
        $this->addMetadata();
        $this->container['database']->query(sprintf('CREATE TABLE `%s` (`id` TEXT PRIMARY KEY)', self::TABLE));

        $tester = $this->runCommand(new DbSyncCommand(), [ '--create-only' => true ]);

        $this->assertStringContainsString('unchanged: 1 table', $tester->getDisplay());
        $this->assertArrayNotHasKey('position', $this->columns());
    }

    /**
     * @return void
     */
    public function testUnknownTypeIsInvalid()
    {
        $this->addMetadata();

        $tester = $this->runCommand(new DbSyncCommand(), [ 'types' => [ 'foo/bar' ] ]);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertStringContainsString('Unknown object type "foo/bar"', $tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testInstallCreatesConfiguredTypes()
    {
        $this->addMetadata('vendor/pkg/metadata');
        $this->container['admin/install-types'] = [ self::TYPE ];

        $tester = $this->runCommand(new DbInstallCommand());
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Created: 1 table', $tester->getDisplay());

        $tester = $this->runCommand(new DbInstallCommand());
        $this->assertStringContainsString('Created: 0 tables', $tester->getDisplay());
        $this->assertStringContainsString('unchanged: 1 table', $tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testModelList()
    {
        $this->addMetadata();

        $tester = $this->runCommand(new ModelListCommand());
        $this->assertMatchesRegularExpression(
            '/' . preg_quote(self::TYPE, '/')
            . '\s*\|\s*' . preg_quote(SortableModel::class, '/')
            . '\s*\|\s*' . self::TABLE . '/',
            $tester->getDisplay()
        );

        $this->assertMatchesRegularExpression('/' . self::TABLE . '\s*\|\s*missing/', $tester->getDisplay());
        $this->assertStringContainsString('Models (1)', $tester->getDisplay());
        $this->assertStringContainsString('1 table is not created yet.', $tester->getDisplay());

        $tester = $this->runCommand(new ModelListCommand(), [ '--existing' => true ]);
        $this->assertStringContainsString('No models found.', $tester->getDisplay());

        $this->runCommand(new DbSyncCommand());
        $tester = $this->runCommand(new ModelListCommand(), [ '--existing' => true ]);
        $this->assertMatchesRegularExpression('/' . self::TABLE . '\s*\|\s*exists/', $tester->getDisplay());
        $this->assertStringNotContainsString('not created yet', $tester->getDisplay());

        $tester = $this->runCommand(new ModelListCommand(), [ 'filter' => 'nothing' ]);
        $this->assertStringContainsString('No models found.', $tester->getDisplay());
    }

    /**
     * A package model is only listed with --all, or once its table exists.
     *
     * @return void
     */
    public function testModelListHidesUnusedPackageModels()
    {
        $this->addMetadata('vendor/pkg/metadata');

        $tester = $this->runCommand(new ModelListCommand());
        $this->assertStringNotContainsString(self::TYPE, $tester->getDisplay());
        $this->assertStringContainsString(
            '1 package model not used by the project is not shown (use --all).',
            $tester->getDisplay()
        );

        $tester = $this->runCommand(new ModelListCommand(), [ '--all' => true ]);
        $this->assertStringContainsString(self::TYPE, $tester->getDisplay());
        $this->assertStringNotContainsString('not shown', $tester->getDisplay());

        $this->runCommand(new DbSyncCommand(), [ 'types' => [ self::TYPE ] ]);
        $tester = $this->runCommand(new ModelListCommand());
        $this->assertMatchesRegularExpression('/' . self::TABLE . '\s*\|\s*exists/', $tester->getDisplay());
        $this->assertStringNotContainsString('not shown', $tester->getDisplay());
    }
}
