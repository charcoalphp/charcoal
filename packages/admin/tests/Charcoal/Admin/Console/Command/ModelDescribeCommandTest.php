<?php

namespace Charcoal\Tests\Admin\Console\Command;

use Charcoal\Admin\Console\Command\ModelDescribeCommand;
use Charcoal\Tests\AbstractTestCase;
use Charcoal\Tests\Admin\ContainerProvider;
use Pimple\Container;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests `model:describe` with the admin user and role models, on SQLite.
 *
 * @covers \Charcoal\Admin\Console\Command\ModelDescribeCommand
 */
class ModelDescribeCommandTest extends AbstractTestCase
{
    /**
     * @var Container
     */
    private $container;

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

        $this->container = $container;
    }

    /**
     * @param  array $input The command input.
     * @return CommandTester
     */
    private function runCommand(array $input): CommandTester
    {
        $command = new ModelDescribeCommand();
        $command->setContainer($this->container);

        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }

    /**
     * @return void
     */
    public function testDescribesModel()
    {
        $tester  = $this->runCommand([ 'type' => 'charcoal/admin/user' ]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Class  Charcoal\\Admin\\User', $display);
        $this->assertStringContainsString('Table  charcoal_admin_users (missing', $display);
        $this->assertStringContainsString('Key    id', $display);
        $this->assertMatchesRegularExpression('/\| email +\| email +\| +\| yes +\| +\| email +\|/', $display);
        $this->assertMatchesRegularExpression(
            '/\| roles +\| object \(charcoal\/admin\/user\/acl-role\) +\| +\| +\| yes +\| roles +\|/',
            $display
        );
        $this->assertMatchesRegularExpression('/\| last_login_date +\| date-time /', $display);

        // Interfaces first, the model's own file last, relative to the base path.
        $this->assertMatchesRegularExpression(
            '#\d\. .*charcoal/user/user-interface\.json\n +\d\. metadata/charcoal/admin/user\.json\n#',
            $display
        );
    }

    /**
     * @return void
     */
    public function testDescribesModelAsJson()
    {
        $tester = $this->runCommand([ 'type' => 'charcoal/admin/user/acl-role', '--json' => true ]);
        $data   = json_decode($tester->getDisplay(), true);

        $this->assertSame('charcoal_admin_acl_roles', $data['table']);
        $this->assertSame('ident', $data['key']);

        $properties = array_column($data['properties'], null, 'ident');
        $this->assertTrue($properties['name']['l10n']);
        $this->assertSame([ 'name_en' ], array_keys($properties['name']['columns']));
        $this->assertStringContainsString('name_en', $properties['name']['columns']['name_en']);
        $this->assertSame('metadata/charcoal/admin/user/acl-role.json', end($data['files'])['file']);
    }

    /**
     * @return void
     */
    public function testUnknownType()
    {
        $tester = $this->runCommand([ 'type' => 'acl-role' ]);

        $this->assertSame(2, $tester->getStatusCode());
        $this->assertStringContainsString('Unknown model type "acl-role"', $tester->getDisplay());
        $this->assertStringContainsString('charcoal/admin/user/acl-role', $tester->getDisplay());
    }
}
