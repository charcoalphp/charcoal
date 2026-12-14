<?php

namespace Charcoal\Tests\App\Console;

use Charcoal\App\AppConfig;
use Charcoal\App\Console\Application;
use Charcoal\Tests\AbstractTestCase;
use Charcoal\Tests\App\Console\Fixture\BarCommand;
use Charcoal\Tests\App\Console\Fixture\ClosingLineCommand;
use Charcoal\Tests\App\Console\Fixture\FooCommand;
use Charcoal\Tests\App\Console\Fixture\HelperCommand;
use Charcoal\Tests\App\Console\Fixture\OldNamesCommand;
use Charcoal\Tests\App\Console\Fixture\OptionsScript;
use Charcoal\Tests\App\Console\Fixture\SetupModule;
use Charcoal\App\Console\Command\ScriptProxyCommand;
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

    public function testScriptsBecomeProxyCommands()
    {
        $application = $this->createApplication([
            'routes' => [
                'scripts' => [
                    'foo/bar-baz' => [
                        'ident'       => 'app/script/foo',
                        'description' => 'Does foo',
                    ],
                    'custom' => [
                        'ident' => 'app/script/custom',
                        'route' => '/custom/route',
                    ],
                    'item/{id}' => [
                        'ident' => 'app/script/item',
                    ],
                    'disabled' => false,
                ],
            ],
        ]);

        $command = $application->get('foo:bar-baz');
        $this->assertInstanceOf(ScriptProxyCommand::class, $command);
        $this->assertSame('foo/bar-baz', $command->getScriptRoute());
        $this->assertSame([], $command->getAliases());
        $this->assertFalse($command->isHidden());
        $this->assertSame('Does foo', $command->getDescription());
        $this->assertStringContainsString('foo/bar-baz', $command->getHelp());

        // The route is a hidden command that runs the same script.
        $oldName = $application->get('foo/bar-baz');
        $this->assertInstanceOf(ScriptProxyCommand::class, $oldName);
        $this->assertTrue($oldName->isHidden());
        $this->assertSame('foo/bar-baz', $oldName->getScriptRoute());
        $this->assertStringContainsString('foo:bar-baz', $oldName->getHelp());

        // The `route` option wins over the key.
        $this->assertTrue($application->has('custom:route'));
        $this->assertFalse($application->has('custom'));
        // Without a description, the script's ident is used.
        $this->assertSame('app/script/custom', $application->get('custom:route')->getDescription());

        // Routes with placeholders and disabled entries are skipped.
        $this->assertFalse($application->has('item:{id}'));
        $this->assertFalse($application->has('disabled'));
    }

    public function testCommandsWinOverScripts()
    {
        $application = $this->createApplication([
            'routes' => [
                'scripts' => [
                    'fixture/foo' => [ 'ident' => 'app/script/foo' ],
                    'fixture/bar' => [ 'ident' => 'app/script/bar' ],
                ],
            ],
            'console' => [
                'commands' => [ FooCommand::class, BarCommand::class ],
            ],
        ]);

        // Both script routes are taken by the commands' names and aliases.
        $this->assertInstanceOf(FooCommand::class, $application->get('fixture/foo'));
        $this->assertInstanceOf(FooCommand::class, $application->get('fixture:foo'));
        $this->assertInstanceOf(BarCommand::class, $application->get('fixture/bar'));
        $this->assertInstanceOf(BarCommand::class, $application->get('fixture:bar'));
    }

    public function testScriptsCanSetTheirCommandName()
    {
        $application = $this->createApplication([
            'routes' => [
                'scripts' => [
                    'foo/bar' => [
                        'ident'   => 'app/script/foo',
                        'command' => 'nice:name',
                    ],
                    // `fixture:foo` is taken by FooCommand: the other names are kept.
                    'baz/qux' => [
                        'ident'   => 'app/script/baz',
                        'command' => 'fixture:foo',
                    ],
                ],
            ],
            'console' => [
                'commands' => [ FooCommand::class ],
            ],
        ]);

        $command = $application->get('nice:name');
        $this->assertInstanceOf(ScriptProxyCommand::class, $command);
        $this->assertSame('nice:name', $command->getName());
        $this->assertSame([], $command->getAliases());
        foreach ([ 'foo:bar', 'foo/bar' ] as $oldName) {
            $this->assertTrue($application->get($oldName)->isHidden());
            $this->assertSame('foo/bar', $application->get($oldName)->getScriptRoute());
            $this->assertStringContainsString($oldName, $command->getHelp());
        }

        $this->assertInstanceOf(FooCommand::class, $application->get('fixture:foo'));
        $command = $application->get('baz:qux');
        $this->assertInstanceOf(ScriptProxyCommand::class, $command);
        $this->assertFalse($command->isHidden());
        $this->assertTrue($application->get('baz/qux')->isHidden());
    }

    public function testModulesCanAddScripts()
    {
        $application = $this->createApplication([
            'modules' => [
                'charcoal/tests/app/console/fixture/scripts' => [],
            ],
        ]);

        $command = $application->get('module:thing:run');
        $this->assertInstanceOf(ScriptProxyCommand::class, $command);
        $this->assertSame('module/thing/run', $command->getScriptRoute());
    }

    /**
     * @param  array $scripts Extra script routes.
     * @return Application
     */
    private function createScriptApplication(array $scripts = []): Application
    {
        OptionsScript::$created = 0;
        OptionsScript::$setup = null;
        SetupModule::$setups = 0;

        $application = $this->createApplication([
            'routes' => [
                'scripts' => array_replace([
                    'fixture/options' => [
                        'ident'   => 'charcoal/tests/app/console/fixture/options',
                        'command' => 'fixture:options',
                    ],
                    'fixture/broken' => [
                        'ident' => 'charcoal/tests/app/console/fixture/broken',
                    ],
                    'fixture/missing' => [
                        'ident' => 'charcoal/tests/app/console/fixture/missing',
                    ],
                ], $scripts),
            ],
        ]);
        $application->setAutoExit(false);

        return $application;
    }

    public function testScriptDefinitionIsLoadedLazily()
    {
        $application = $this->createScriptApplication();

        $tester = new ApplicationTester($application);
        $this->assertSame(0, $tester->run([ 'command' => 'list' ]));
        $this->assertStringContainsString('fixture:options', $tester->getDisplay());

        $command = $application->get('fixture:options');
        $this->assertSame('fixture/options', $command->getScriptRoute());

        // Listing or looking up the command does not create the script.
        $this->assertSame(0, OptionsScript::$created);

        $definition = $command->getDefinition();
        $this->assertSame(1, OptionsScript::$created);
        $this->assertTrue($definition->hasOption('name'));
        $this->assertTrue($definition->hasOption('late'));
        $this->assertTrue($definition->hasOption('interactive'));
        $this->assertFalse($definition->hasOption('help'));
        $this->assertStringContainsString('(-n for this script)', $definition->getOption('name')->getDescription());

        // Loaded once, and shared with the old names.
        $oldName = $application->get('fixture/options');
        $this->assertSame(
            array_keys($definition->getOptions()),
            array_keys($oldName->getNativeDefinition()->getOptions())
        );
        $this->assertSame(1, OptionsScript::$created);
    }

    public function testRunningScriptDoesNotLoadDefinition()
    {
        $application = $this->createScriptApplication();

        $command = $application->get('fixture:options');
        $this->assertFalse($command->wantsConsoleHelp([ '--name', 'foo' ]));
        $this->assertSame(0, OptionsScript::$created);
    }

    public function testHelpShowsScriptDefinition()
    {
        $application = $this->createScriptApplication();

        $tester = new ApplicationTester($application);
        $this->assertSame(0, $tester->run([ 'command' => 'help', 'command_name' => 'fixture:options' ]));

        $output = $tester->getDisplay();
        $this->assertStringContainsString('--name=NAME', $output);
        $this->assertStringContainsString('The name. (-n for this script)', $output);
        $this->assertStringContainsString('Its options are read by the script itself.', $output);
        $this->assertStringContainsString('Old names: fixture/options', $output);
        $this->assertStringNotContainsString('--help</info>', $output);
    }

    public function testFailingScriptKeepsDefaultHelp()
    {
        $application = $this->createScriptApplication();

        foreach ([ 'fixture:broken', 'fixture:missing' ] as $name) {
            $tester = new ApplicationTester($application);
            $this->assertSame(0, $tester->run([ 'command' => 'help', 'command_name' => $name ]), $name);

            $output = $tester->getDisplay();
            $this->assertStringContainsString('Its options are parsed by the script itself.', $output);
            $this->assertStringContainsString('To see them, run:', $output);

            // `--help` goes to the script.
            $this->assertFalse($application->get($name)->wantsConsoleHelp([ '--help' ]));
        }
    }

    public function testWantsConsoleHelp()
    {
        $application = $this->createScriptApplication();

        $command = $application->get('fixture:options');
        $this->assertTrue($command->wantsConsoleHelp([ '--help' ]));
        $this->assertTrue($command->wantsConsoleHelp([ '--name', 'x', '-h' ]));
        $this->assertFalse($command->wantsConsoleHelp([ '--', '--help' ]));
        $this->assertFalse($command->wantsConsoleHelp([]));

        // Old names keep the script's own usage.
        $this->assertFalse($application->get('fixture/options')->wantsConsoleHelp([ '--help' ]));
    }

    public function testModuleSetupsRunOnceBeforeTheirScripts()
    {
        OptionsScript::$created = 0;
        SetupModule::$setups = 0;

        $application = $this->createApplication([
            'modules' => [
                'charcoal/tests/app/console/fixture/setup' => [],
            ],
            'routes' => [
                'scripts' => [
                    'other/options' => [ 'ident' => 'charcoal/tests/app/console/fixture/options' ],
                ],
            ],
        ]);

        // Scripts outside the prefix do not run the setup.
        $application->get('other:options')->getDefinition();
        $this->assertSame(0, SetupModule::$setups);
        $this->assertNull(OptionsScript::$setup);

        $application->get('setup:one')->getDefinition();
        $application->get('setup:two')->getDefinition();
        $this->assertSame(1, SetupModule::$setups);
        $this->assertSame('registered', OptionsScript::$setup);
        $this->assertSame(3, OptionsScript::$created);

        // The application's own container is left as is.
        $this->assertFalse(isset($application->getContainer()['fixture/setup']));
    }

    /**
     * Run the application with the given environment variables, then restore them.
     *
     * @param  Application $application The application.
     * @param  array       $input       The input.
     * @param  array       $options     The tester options.
     * @param  array       $env         Environment variables (NULL unsets one).
     * @return ApplicationTester
     */
    private function runWithEnv(Application $application, array $input, array $options, array $env): ApplicationTester
    {
        $env = array_replace([ 'LC_ALL' => 'C.UTF-8', 'CI' => null, 'NO_COLOR' => null ], $env);

        $previous = [];
        foreach ($env as $name => $value) {
            $previous[$name] = getenv($name);
            putenv(($value === null) ? $name : $name . '=' . $value);
        }

        try {
            $application->setAutoExit(false);
            $tester = new ApplicationTester($application);
            $tester->run($input, $options);
        } finally {
            foreach ($previous as $name => $value) {
                putenv(($value === false) ? $name : $name . '=' . $value);
            }
        }

        return $tester;
    }

    public function testListShowsHeaderInTerminal()
    {
        $application = $this->createApplication([ 'project_name' => 'Demo' ]);
        $tester = $this->runWithEnv($application, [ 'command' => 'list' ], [ 'decorated' => true ], []);

        $display = preg_replace('/\e\[[\d;]*m/', '', $tester->getDisplay());
        $this->assertStringContainsString('⣿⣿⣿', $display);
        $this->assertStringContainsString('PHP ' . PHP_VERSION . ' · Demo', $display);
        $this->assertStringContainsString('Fait à Montréal par Locomotive 🚂', $display);
    }

    public function testListWithoutHeader()
    {
        $cases = [
            'not decorated' => [ [], [ 'decorated' => false ], [] ],
            'quiet'         => [ [ '-q' => true ], [ 'decorated' => true ], [] ],
            'CI'            => [ [], [ 'decorated' => true ], [ 'CI' => 'true' ] ],
            'NO_COLOR'      => [ [], [ 'decorated' => true ], [ 'NO_COLOR' => '1' ] ],
            'banner off'    => [ [], [ 'decorated' => true ], [], [ 'console' => [ 'banner' => false ] ] ],
        ];

        foreach ($cases as $name => $case) {
            $application = $this->createApplication(($case[3] ?? []));
            $tester = $this->runWithEnv($application, ([ 'command' => 'list' ] + $case[0]), $case[1], $case[2]);

            $display = preg_replace('/\e\[[\d;]*m/', '', $tester->getDisplay());
            $this->assertStringNotContainsString('Locomotive', $display, $name);
            if ($name !== 'quiet') {
                $this->assertStringStartsWith('Charcoal ' . $application->getVersion(), $display, $name);
            }
        }
    }

    public function testAboutShowsHeaderInTerminal()
    {
        $application = $this->createApplication([ 'project_name' => 'Demo' ]);

        $tester = $this->runWithEnv($application, [ 'command' => 'about' ], [ 'decorated' => true ], []);
        $this->assertStringContainsString('Fait à Montréal par Locomotive', $tester->getDisplay());

        $tester = $this->runWithEnv($application, [ 'command' => 'about' ], [ 'decorated' => false ], []);
        $this->assertStringNotContainsString('Locomotive', $tester->getDisplay());

        $input  = [ 'command' => 'about', '--json' => true ];
        $tester = $this->runWithEnv($application, $input, [ 'decorated' => true ], []);
        $this->assertIsArray(json_decode($tester->getDisplay(), true));
    }

    public function testVersionLine()
    {
        $application = $this->createApplication();
        $version = 'Charcoal ' . $application->getVersion();

        $tester = $this->runWithEnv($application, [ '--version' => true ], [ 'decorated' => true ], []);
        $this->assertSame($version . ' 🚂', trim(preg_replace('/\e\[[\d;]*m/', '', $tester->getDisplay())));

        $tester = $this->runWithEnv($application, [ '--version' => true ], [ 'decorated' => false ], []);
        $this->assertSame($version, trim($tester->getDisplay()));

        $env    = [ 'LC_ALL' => 'C' ];
        $tester = $this->runWithEnv($application, [ '--version' => true ], [ 'decorated' => true ], $env);
        $this->assertSame($version, trim(preg_replace('/\e\[[\d;]*m/', '', $tester->getDisplay())));
    }

    public function testFindAlternatives()
    {
        $application = $this->createApplication([
            'routes' => [
                'scripts' => [
                    'admin/user/create' => [ 'ident' => 'app/script/foo', 'command' => 'user:create' ],
                    'admin/user/list'   => [ 'ident' => 'app/script/bar', 'command' => 'user:list' ],
                ],
            ],
            'console' => [
                'commands' => [ FooCommand::class ],
            ],
        ]);

        // A typo in a slash route suggests the current name, not the old one.
        $this->assertSame([ 'user:create' ], $application->findAlternatives('/admin/usr/create'));
        // A typo in a colon name.
        $this->assertSame([ 'user:list' ], $application->findAlternatives('user:lst'));
        $this->assertSame([ 'fixture:foo' ], $application->findAlternatives('fixture:fo'));
        // A prefix lists every match, closest first.
        $this->assertSame([ 'user:list', 'user:create' ], $application->findAlternatives('user'));
        $this->assertSame([ 'user:list' ], $application->findAlternatives('user', 1));
        // Nothing close, or nothing typed.
        $this->assertSame([], $application->findAlternatives('foobarbaz'));
        $this->assertSame([], $application->findAlternatives('/'));
        // Hidden commands are never suggested.
        $this->assertNotContains('_complete', $application->findAlternatives('_complet'));
    }

    public function testClosingLine()
    {
        $application = $this->createApplication([
            'console' => [ 'commands' => [ ClosingLineCommand::class, FooCommand::class ] ],
        ]);
        $strip = function (ApplicationTester $tester): string {
            return preg_replace('/\e\[[\d;]*m/', '', $tester->getDisplay());
        };

        $tester = $this->runWithEnv($application, [ 'command' => 'fixture:closing' ], [ 'decorated' => true ], []);
        $this->assertMatchesRegularExpression('/Working\n ✔ Done in \d+ ms\n$/', $strip($tester));

        // The time spent before `restartClosingTimer()` is not counted.
        $input  = [ 'command' => 'fixture:closing', '--wait' => true ];
        $tester = $this->runWithEnv($application, $input, [ 'decorated' => true ], []);
        $this->assertMatchesRegularExpression('/ ✔ Done in \d+ ms\n$/', $strip($tester));

        // Once, when a command runs another one.
        $input  = [ 'command' => 'fixture:closing', '--nested' => true ];
        $tester = $this->runWithEnv($application, $input, [ 'decorated' => true ], []);
        $this->assertSame(1, substr_count($strip($tester), 'Done in'));

        $cases = [
            'not decorated'  => [ [], [ 'decorated' => false ] ],
            'failure'        => [ [ '--fail' => true ], [ 'decorated' => true ] ],
            'not opted in'   => [ [ 'command' => 'fixture:foo' ], [ 'decorated' => true ] ],
        ];
        foreach ($cases as $name => [ $input, $options ]) {
            $input  = array_replace([ 'command' => 'fixture:closing' ], $input);
            $tester = $this->runWithEnv($application, $input, $options, []);
            $this->assertStringNotContainsString('Done in', $strip($tester), $name);
        }
    }

    public function testCommandsCanReplaceScriptsWithOldNames()
    {
        $application = $this->createApplication([
            'routes' => [
                'scripts' => [
                    'foo/bar' => [ 'ident' => 'app/script/foo', 'command' => 'nice:name' ],
                ],
            ],
            'console' => [
                'commands' => [ OldNamesCommand::class ],
            ],
        ]);

        $this->assertInstanceOf(OldNamesCommand::class, $application->get('nice:name'));
        $this->assertFalse($application->get('nice:name')->isHidden());

        foreach ([ 'foo/bar', 'foo:bar' ] as $oldName) {
            $command = $application->get($oldName);
            $this->assertInstanceOf(OldNamesCommand::class, $command, $oldName);
            $this->assertTrue($command->isHidden(), $oldName);
            $this->assertStringContainsString('Old name of', $command->getHelp());
        }

        // The script is not registered at all.
        foreach ($application->all() as $command) {
            $this->assertNotInstanceOf(ScriptProxyCommand::class, $command);
        }

        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        $tester->run([ 'command' => 'foo/bar' ]);
        $this->assertSame('Ran foo/bar', trim($tester->getDisplay()));

        $tester->run([ 'command' => 'list', '--raw' => true ]);
        $this->assertStringContainsString('nice:name', $tester->getDisplay());
        $this->assertStringNotContainsString('foo/bar', $tester->getDisplay());
    }

    public function testRoutesFromConfig()
    {
        $this->assertSame([], ScriptProxyCommand::routesFromConfig(null));
        $this->assertSame(
            [ 'admin/user/create' => [ 'ident' => 'x' ] ],
            ScriptProxyCommand::routesFromConfig([ '/user/create/' => [ 'ident' => 'x' ] ], '/admin/')
        );
        $this->assertSame('admin:user:create', ScriptProxyCommand::commandName('/admin/user/create'));
    }
}
