<?php

namespace Charcoal\Tests\App;

use Charcoal\Tests\AbstractTestCase;

/**
 * Runs `bin/charcoal` as a subprocess against a fixture project.
 *
 * The fixture has its own `vendor/autoload.php`, so the CLI picks it up
 * from the current working directory and uses the fixture as base path.
 */
class CliSmokeTest extends AbstractTestCase
{
    /**
     * @param  string ...$args The CLI arguments (script route or command name, options).
     * @return array{0: int, 1: string} The exit code and the combined output.
     */
    private function runCli(string ...$args): array
    {
        $bin     = dirname(__DIR__, 3) . '/bin/charcoal';
        $project = __DIR__ . '/Fixture/cli-project';

        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($bin);
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }

        $cwd = getcwd();
        chdir($project);
        exec($command . ' 2>&1', $output, $exitCode);
        chdir($cwd);

        return [ $exitCode, implode("\n", $output) ];
    }

    public function testScriptRunsFromPublicPath()
    {
        [ $exitCode, $output ] = $this->runCli('test/hello');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Hello from', $output);
        $this->assertStringEndsWith('cli-project/www', $output);
    }

    public function testLeadingSlashIsOptional()
    {
        [ $exitCode, $output ] = $this->runCli('/test/hello');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Hello from', $output);
    }

    public function testUnknownScriptExitsWithError()
    {
        [ $exitCode, $output ] = $this->runCli('test/missing');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Script "/test/missing" not found', $output);
    }

    public function testFailingScriptExitsWithError()
    {
        [ $exitCode, $output ] = $this->runCli('test/fail');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Something went wrong! [Fixture failure]', $output);
    }

    public function testScriptAcceptsExtraArguments()
    {
        [ $exitCode, $output ] = $this->runCli('test/hello', '--foo', 'bar');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Hello from', $output);
    }

    public function testNoArgumentRunsList()
    {
        [ $exitCode, $output ] = $this->runCli();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Available commands:', $output);
        $this->assertStringContainsString('test:hello', $output);
        $this->assertStringContainsString('test:provider', $output);
    }

    public function testVersionOptionRunsConsole()
    {
        [ $exitCode, $output ] = $this->runCli('--version');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringStartsWith('Charcoal ', $output);
    }

    public function testConfigCommandRunsThroughConsole()
    {
        [ $exitCode, $output ] = $this->runCli('test:hello');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Hello from command in', $output);
        $this->assertStringEndsWith('cli-project', $output);
    }

    public function testProviderCommandRunsThroughConsole()
    {
        [ $exitCode, $output ] = $this->runCli('test:provider');

        $this->assertSame(3, $exitCode, $output);
        $this->assertStringContainsString('Provider command failed', $output);
    }

    public function testCommandAliasWinsOverScriptRoute()
    {
        [ $exitCode, $output ] = $this->runCli('test/shadowed');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Hello from command in', $output);
    }

    public function testCommandHelp()
    {
        [ $exitCode, $output ] = $this->runCli('help', 'test:hello');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Fixture command from the config', $output);
    }

    public function testScriptRunsByCommandName()
    {
        [ $exitCode, $output ] = $this->runCli('test:args', '--name', 'Charcoal');

        $this->assertSame(0, $exitCode, $output);
        // The script sees the legacy route, as before.
        $this->assertStringContainsString('route=test/args', $output);
        $this->assertStringContainsString('Hello Charcoal', $output);
    }

    public function testScriptRunsByCustomName()
    {
        [ $exitCode, $output ] = $this->runCli('fixture:args', '--name', 'Charcoal');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('route=test/args', $output);
        $this->assertStringContainsString('Hello Charcoal', $output);
    }

    public function testScriptRunsByRoute()
    {
        [ $exitCode, $output ] = $this->runCli('test/args', '--name=Charcoal');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('route=test/args', $output);
        $this->assertStringContainsString('Hello Charcoal', $output);
    }

    public function testOldNameHelpComesFromClimate()
    {
        foreach ([ 'test/args', 'test:args' ] as $name) {
            [ $exitCode, $output ] = $this->runCli($name, '--help');

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('Usage:', $output);
            $this->assertStringContainsString('--name name (default: world)', $output);
            $this->assertStringContainsString('Who to greet.', $output);
            $this->assertStringNotContainsString('Options:', $output);
        }
    }

    public function testHelpShowsScriptOptions()
    {
        foreach ([ [ 'help', 'fixture:args' ], [ 'fixture:args', '--help' ], [ 'fixture:args', '-h' ] ] as $args) {
            [ $exitCode, $output ] = $this->runCli(...$args);

            $this->assertSame(0, $exitCode, $output);
            $this->assertStringContainsString('fixture:args [options]', $output);
            $this->assertMatchesRegularExpression('/--name=NAME +Who to greet\. \[default: "world"\]/', $output);
            $this->assertMatchesRegularExpression('/-i, --interactive +Ask any interactive question\./', $output);
            $this->assertStringContainsString('Its options are read by the script itself.', $output);
            $this->assertStringContainsString('Old names: test:args, test/args', $output);
        }
    }

    public function testShortHelpGoesToScriptThatUsesIt()
    {
        [ $exitCode, $output ] = $this->runCli('test:hard', '-h');

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame('hard=yes', $output);

        // `--help` still shows the Symfony help, with `-h` explained.
        [ $exitCode, $output ] = $this->runCli('test:hard', '--help');

        $this->assertSame(0, $exitCode, $output);
        $this->assertMatchesRegularExpression('/--hard +Delete for good\. \(-h for this script\)/', $output);
    }

    public function testHelpForUnreadableScriptGoesToScript()
    {
        [ $exitCode, $output ] = $this->runCli('help', 'test:broken');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Its options are parsed by the script itself.', $output);
        $this->assertStringContainsString('To see them, run:', $output);

        // `--help` is passed to the script, which fails as before.
        [ $exitCode, $output ] = $this->runCli('test:broken', '--help');

        $this->assertSame(1, $exitCode, $output);
        $this->assertStringContainsString('Something went wrong!', $output);
    }

    public function testListShowsScripts()
    {
        [ $exitCode, $output ] = $this->runCli('list');

        $this->assertSame(0, $exitCode, $output);
        $this->assertMatchesRegularExpression(
            '/fixture:args +Fixture script with arguments/',
            $output
        );
        $this->assertStringContainsString('test:fail', $output);
        // Old names are hidden.
        $this->assertStringNotContainsString('test/args', $output);
        $this->assertStringNotContainsString('test:args', $output);
    }

    public function testHelpListsOldNames()
    {
        [ $exitCode, $output ] = $this->runCli('help', 'fixture:args');

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Old names: test:args, test/args', $output);
    }

    public function testListAsJson()
    {
        [ $exitCode, $output ] = $this->runCli('list', '--format=json');

        $this->assertSame(0, $exitCode, $output);
        $data = json_decode($output, true);
        $names = array_column($data['commands'], 'name');
        $this->assertContains('fixture:args', $names);

        $commands = array_column($data['commands'], null, 'name');
        $this->assertArrayHasKey('name', $commands['fixture:args']['definition']['options']);
    }

    public function testCompletionSuggestsScriptOptions()
    {
        // What the bash completion script sends for `charcoal fixture:args --<TAB>`.
        [ $exitCode, $output ] = $this->runCli(
            '_complete',
            '--no-interaction',
            '-sbash',
            '-c2',
            '-icharcoal',
            '-ifixture:args',
            '-i--'
        );

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('--name', $output);
        $this->assertStringContainsString('--dry-run', $output);
    }

    public function testCompletionSuggestsScripts()
    {
        // What the bash completion script sends for `charcoal fix<TAB>`.
        [ $exitCode, $output ] = $this->runCli(
            '_complete',
            '--no-interaction',
            '-sbash',
            '-c1',
            '-icharcoal',
            '-ifix'
        );

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('fixture:args', $output);
        // Old names are hidden, so they are not suggested.
        $this->assertStringNotContainsString('test:args', $output);
    }

    public function testFailingScriptByCommandName()
    {
        [ $exitCode, $output ] = $this->runCli('test:fail');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Something went wrong! [Fixture failure]', $output);
    }

    public function testAppCommandsRunThroughConsole()
    {
        [ $exitCode, $output ] = $this->runCli('route:list', '--type=script', '--json');

        $this->assertSame(0, $exitCode, $output);
        $this->assertContains('test/args', array_column(json_decode($output, true), 'path'));

        [ $exitCode, $output ] = $this->runCli('config:show', 'routes.scripts.test/args.command');

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame('fixture:args', $output);

        [ $exitCode, $output ] = $this->runCli('about', '--json');

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(PHP_VERSION, json_decode($output, true)['php']['Version']);
    }
}
