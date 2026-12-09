<?php

namespace Charcoal\Tests\App\Console\Command;

use Charcoal\App\AppConfig;
use Charcoal\App\AppContainer;
use Charcoal\App\Console\Command\AboutCommand;
use Charcoal\Tests\AbstractTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @coversDefaultClass \Charcoal\App\Console\Command\AboutCommand
 */
class AboutCommandTest extends AbstractTestCase
{
    /**
     * @param  array $data Extra config data.
     * @return CommandTester
     */
    private function createTester(array $data = []): CommandTester
    {
        $config = new AppConfig(array_replace([
            'base_path'    => sys_get_temp_dir(),
            'public_path'  => sys_get_temp_dir() . '/www',
            'project_name' => 'Demo',
            'modules'      => [ 'charcoal/admin/module' => [] ],
            'metadata'     => [ 'paths' => [ 'metadata/' ] ],
            'cache'        => [ 'types' => [ 'memory' ] ],
        ], $data));

        $command = new AboutCommand();
        $command->setContainer(new AppContainer([ 'config' => $config ]));

        return new CommandTester($command);
    }

    public function testShowsProjectInfo()
    {
        $tester = $this->createTester([
            'databases' => [
                'default' => [
                    'type'     => 'sqlite',
                    'database' => ':memory:',
                    'hostname' => '',
                    'username' => '',
                    'password' => '',
                ],
            ],
        ]);
        $this->assertSame(0, $tester->execute([]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('Demo', $display);
        $this->assertStringContainsString(PHP_VERSION, $display);
        $this->assertStringContainsString(sys_get_temp_dir() . '/www', $display);
        $this->assertMatchesRegularExpression('/Driver\s+sqlite/', $display);
        $this->assertMatchesRegularExpression('/Status\s+connected/', $display);
        $this->assertMatchesRegularExpression('/Types\s+memory/', $display);
        $this->assertStringContainsString('charcoal/admin/module', $display);
        $this->assertStringContainsString('metadata/', $display);
    }

    public function testDatabaseNotConfigured()
    {
        $tester = $this->createTester();
        $tester->execute([]);

        $this->assertMatchesRegularExpression('/Status\s+not configured/', $tester->getDisplay());
    }

    public function testDatabaseNotConnected()
    {
        $tester = $this->createTester([
            'databases' => [
                'default' => [
                    'type'     => 'sqlite',
                    'database' => '/nonexistent/folder/db.sqlite',
                    'hostname' => '',
                    'username' => '',
                    'password' => '',
                ],
            ],
        ]);
        $this->assertSame(0, $tester->execute([]));

        $this->assertMatchesRegularExpression('/Status\s+not connected/', $tester->getDisplay());
    }

    public function testJson()
    {
        $tester = $this->createTester();
        $tester->execute([ '--json' => true ]);

        $data = json_decode($tester->getDisplay(), true);
        $this->assertSame('Demo', $data['charcoal']['Project name']);
        $this->assertSame(PHP_VERSION, $data['php']['Version']);
        $this->assertSame([ 'charcoal/admin/module' ], $data['modules']['Modules']);
    }
}
