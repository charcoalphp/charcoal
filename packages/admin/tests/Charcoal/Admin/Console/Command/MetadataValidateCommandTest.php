<?php

namespace Charcoal\Tests\Admin\Console\Command;

use Charcoal\Admin\Console\Command\MetadataValidateCommand;
use Charcoal\Model\Service\MetadataLoader;
use Charcoal\Model\Service\ModelFinder;
use Charcoal\Tests\AbstractTestCase;
use Charcoal\Tests\Admin\ContainerProvider;
use Pimple\Container;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests `metadata:validate` with the admin metadata, plus a fixture folder that
 * adds errors to `charcoal/admin/user`, an invalid JSON file, and an admin folder
 * (`admin/…`) for `charcoal/admin/user/acl-role`.
 *
 * @covers \Charcoal\Admin\Console\Command\MetadataValidateCommand
 */
class MetadataValidateCommandTest extends AbstractTestCase
{
    private const FIXTURE_PATH = 'tests/Charcoal/Admin/Console/Command/Fixture/metadata-validate';

    /**
     * @var Container
     */
    private $container;

    /**
     * A temporary project folder, for the tests that create one.
     *
     * @var string|null
     */
    private $tmpPath;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $container = new Container();
        $provider  = new ContainerProvider();
        $provider->registerBaseServices($container);
        $provider->registerViewServiceProvider($container);
        $provider->registerModelServiceProvider($container);
        $provider->registerTranslatorServiceProvider($container);

        // First, so its values replace those of the admin metadata.
        $paths = $container['config']['metadata.paths'];
        array_unshift($paths, self::FIXTURE_PATH);
        $container['config']['metadata.paths'] = $paths;

        $this->container = $container;
    }

    /**
     * The metadata loader keeps the merged metadata in a static cache: clear it,
     * so the fixture's errors do not reach the other tests.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $cache = new \ReflectionProperty(MetadataLoader::class, 'metadataCache');
        $cache->setAccessible(true);
        $cache->setValue(null, []);

        if ($this->tmpPath !== null) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmpPath, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->tmpPath);
        }
    }

    /**
     * @param  array $input The command input.
     * @return CommandTester
     */
    private function runCommand(array $input): CommandTester
    {
        $command = new MetadataValidateCommand();
        $command->setContainer($this->container);

        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }

    /**
     * @return void
     */
    public function testValidTypeHasNoErrors()
    {
        $tester = $this->runCommand([ 'types' => [ 'charcoal/admin/user/acl-role' ] ]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('No errors in 1 metadata type.', $tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testReportsModelErrors()
    {
        $tester  = $this->runCommand([ 'types' => [ 'charcoal/admin/user' ] ]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('charcoal/admin/user', $display);
        $this->assertStringContainsString('properties.bad_type  Unknown property type "not-a-property-type"', $display);
        $this->assertStringContainsString('properties.no_type  The property has no type', $display);
        $this->assertStringContainsString('properties.bad_ref.obj_type  Unknown model "test/missing-model"', $display);
        $this->assertStringContainsString('admin.lists.broken.properties  Unknown property "ghost_list"', $display);
        $this->assertStringContainsString(
            'admin.forms.default.groups.broken.properties  Unknown property "ghost_group"',
            $display
        );
        $this->assertStringContainsString(
            'admin.forms.default.groups.extra  Unknown form group "unknown-group"',
            $display
        );
        $this->assertStringContainsString('admin.default_form  Unknown form "missing-form"', $display);
        $this->assertStringNotContainsString('"email"', $display);
        $this->assertStringContainsString('7 errors in 1 of 1 metadata type.', $display);
    }

    /**
     * @return void
     */
    public function testReportsInvalidJson()
    {
        $tester = $this->runCommand([ 'types' => [ 'test/invalid' ], '--json' => true ]);
        $data   = json_decode($tester->getDisplay(), true);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame(1, $data['types']);
        $this->assertCount(1, $data['errors']);
        $this->assertSame('test/invalid', $data['errors'][0]['type']);
        $this->assertSame(self::FIXTURE_PATH . '/test/invalid.json', $data['errors'][0]['path']);
        $this->assertStringStartsWith('Invalid JSON: ', $data['errors'][0]['message']);
    }

    /**
     * The admin folder's `spacer` property is merged into the model, as in the admin,
     * and the admin folder is not listed as a type of its own.
     *
     * @return void
     */
    public function testMergesAdminFolder()
    {
        $tester = $this->runCommand([ 'types' => [ 'charcoal/admin/user/acl-role' ] ]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $tester = $this->runCommand([ 'types' => [ 'admin/charcoal/admin/user/acl-role' ] ]);
        $this->assertSame(2, $tester->getStatusCode());
    }

    /**
     * Without types: the project's types and the package types they name in an
     * `obj_type`; the other package types are skipped, unless `--all` is given.
     *
     * @return void
     */
    public function testChecksProjectAndUsedTypes()
    {
        // The finder only lists the files: the models' metadata comes from the metadata loader.
        $this->tmpPath = sys_get_temp_dir() . '/charcoal-metadata-validate-' . uniqid();
        $files = [
            'metadata/charcoal/admin/user.json',
            'vendor/acme/package/metadata/charcoal/admin/user/acl-role.json',
            'vendor/acme/package/metadata/charcoal/admin/user/auth-token.json',
        ];
        foreach ($files as $file) {
            $path = $this->tmpPath . '/' . $file;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, '{}');
        }

        $this->container['model/finder'] = function (Container $container) {
            return new ModelFinder([
                'factory'   => $container['model/factory'],
                'paths'     => [ 'metadata', 'vendor/acme/package/metadata' ],
                'base_path' => $this->tmpPath,
            ]);
        };

        $tester  = $this->runCommand([ '--json' => true ]);
        $data    = json_decode($tester->getDisplay(), true);
        $types   = array_unique(array_column($data['errors'], 'type'));

        // `charcoal/admin/user` (with the fixture's errors) and `acl-role`, named in its `roles` property.
        $this->assertSame(2, $data['types']);
        $this->assertSame(1, $data['skipped']);
        $this->assertSame([ 'charcoal/admin/user' ], array_values($types));

        $tester = $this->runCommand([ '--all' => true, '--json' => true ]);
        $data   = json_decode($tester->getDisplay(), true);
        $this->assertSame(3, $data['types']);
        $this->assertSame(0, $data['skipped']);
    }

    /**
     * @return void
     */
    public function testUnknownType()
    {
        $tester = $this->runCommand([ 'types' => [ 'test/nope' ] ]);

        $this->assertSame(2, $tester->getStatusCode());
        $this->assertStringContainsString('Unknown metadata type "test/nope".', $tester->getDisplay());
    }
}
