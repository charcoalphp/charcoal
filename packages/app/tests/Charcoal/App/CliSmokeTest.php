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
     * @param  string $route The script route, or empty for no argument.
     * @return array{0: int, 1: string} The exit code and the combined output.
     */
    private function runCli(string $route): array
    {
        $bin     = dirname(__DIR__, 3) . '/bin/charcoal';
        $project = __DIR__ . '/Fixture/cli-project';

        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($bin);
        if ($route !== '') {
            $command .= ' ' . escapeshellarg($route);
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

    public function testMissingArgumentExitsWithError()
    {
        [ $exitCode, $output ] = $this->runCli('');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('requires at least one parameter', $output);
    }
}
