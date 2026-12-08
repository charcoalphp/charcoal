<?php

namespace Charcoal\Tests\App\Console;

use Charcoal\App\AppConfig;
use Charcoal\App\Console\Application;
use Charcoal\Tests\AbstractTestCase;
use Charcoal\Tests\App\Console\Fixture\BarCommand;
use Charcoal\Tests\App\Console\Fixture\FooCommand;
use Charcoal\Tests\App\Console\Fixture\HelperCommand;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Tester\ApplicationTester;

class ApplicationTest extends AbstractTestCase
{
    /**
     * Create an application that uses the given config instead of `config/config.php`.
     *
     * @param  array         $data      The config data.
     * @param  callable|null $configure Called with the container once it exists.
     * @return Application
     */
    private function createApplication(array $data = [], ?callable $configure = null): Application
    {
        $basePath = $this->getProjectPath();

        $config = new AppConfig(array_replace([
            'base_path'   => $basePath,
            'public_path' => $basePath . '/www',
        ], $data));

        $application = new class ($basePath, $config) extends Application {
            /** @var AppConfig */
            private $testConfig;

            /** @var int */
            public $configLoads = 0;

            public function __construct(string $basePath, AppConfig $config)
            {
                $this->testConfig = $config;
                parent::__construct($basePath);
            }

            protected function createAppConfig(): AppConfig
            {
                $this->configLoads++;
                return $this->testConfig;
            }
        };

        if ($configure !== null) {
            $configure($application->getContainer());
        }

        return $application;
    }

    /**
     * @return string
     */
    private function getProjectPath(): string
    {
        return realpath(dirname(__DIR__) . '/Fixture/cli-project');
    }

    public function testBootsLazily()
    {
        $application = $this->createApplication();

        $this->assertSame(0, $application->configLoads);
        $this->assertSame('Charcoal', $application->getName());
        $this->assertNotSame('', $application->getVersion());

        $this->assertTrue($application->has('list'));
        $this->assertSame(1, $application->configLoads);

        // The container is created once.
        $this->assertSame($application->getContainer(), $application->getContainer());
        $this->assertSame(1, $application->configLoads);
    }

    public function testRegistersCommandsFromConfigList()
    {
        $application = $this->createApplication([
            'console' => [
                'commands' => [ FooCommand::class, '\\' . BarCommand::class ],
            ],
        ]);

        $this->assertTrue($application->has('fixture:foo'));
        $this->assertTrue($application->has('fixture/foo'));
        $this->assertTrue($application->has('fixture:bar'));
        $this->assertFalse($application->has('fixture/missing'));
    }

    public function testRegistersCommandsFromContainerService()
    {
        $application = $this->createApplication([], function ($container) {
            $container->extend('console/commands', function (array $commands) {
                $commands[] = FooCommand::class;
                $commands[] = new BarCommand();
                return $commands;
            });
        });

        $this->assertTrue($application->has('fixture:foo'));
        $this->assertTrue($application->has('fixture:bar'));
    }

    public function testConfigMapCanDisableProviderCommands()
    {
        $application = $this->createApplication([
            'console' => [
                'commands' => [
                    FooCommand::class => false,
                    BarCommand::class => true,
                ],
            ],
        ], function ($container) {
            $container->extend('console/commands', function (array $commands) {
                $commands[] = FooCommand::class;
                return $commands;
            });
        });

        $this->assertFalse($application->has('fixture:foo'));
        $this->assertTrue($application->has('fixture:bar'));
    }

    public function testUnknownCommandClassThrows()
    {
        $application = $this->createApplication([
            'console' => [ 'commands' => [ 'App\\Missing\\FooCommand' ] ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('App\\Missing\\FooCommand');
        $application->has('fixture:foo');
    }

    public function testNonCommandClassThrows()
    {
        $application = $this->createApplication([
            'console' => [ 'commands' => [ \stdClass::class ] ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $application->has('fixture:foo');
    }

    public function testMissingConfigFileThrows()
    {
        $application = new Application(__DIR__ . '/does-not-exist');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Charcoal configuration file not found.');
        $application->getAppConfig();
    }

    public function testCommandHelpersUseApplicationContainer()
    {
        $application = $this->createApplication([
            'console' => [ 'commands' => [ HelperCommand::class ] ],
        ]);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $exitCode = $tester->run([ 'command' => 'fixture:helper' ], [ 'capture_stderr_separately' => true ]);

        $this->assertSame(1, $exitCode);

        $output = $tester->getDisplay();
        $this->assertStringContainsString('base=' . $this->getProjectPath() . '/config/', $output);
        $this->assertStringContainsString('public=' . $this->getProjectPath() . '/www', $output);
        $this->assertStringContainsString('logger=', $output);
        $this->assertMatchesRegularExpression('/time=\d+ ms/', $output);
        $this->assertStringContainsString('Oops', $tester->getErrorOutput());
    }

    public function testCommandWithoutContainerThrows()
    {
        $command = new HelperCommand();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('needs a container');
        $command->run(
            new \Symfony\Component\Console\Input\ArrayInput([]),
            new \Symfony\Component\Console\Output\NullOutput()
        );
    }
}
