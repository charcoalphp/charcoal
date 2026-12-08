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
}
