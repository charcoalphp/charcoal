<?php

namespace Charcoal\Tests\App\Console\Command;

use Charcoal\App\AppConfig;
use Charcoal\App\AppContainer;
use Charcoal\App\Console\Command\MakeCommandCommand;
use Charcoal\Tests\AbstractTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @coversDefaultClass \Charcoal\App\Console\Command\MakeCommandCommand
 */
class MakeCommandCommandTest extends AbstractTestCase
{
    /**
     * @var string
     */
    private $basePath;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/charcoal-make-command-' . uniqid();
        mkdir($this->basePath);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->basePath);
    }

    /**
     * @param  array|null $composer The project's composer.json data.
     * @return CommandTester
     */
    private function createTester(?array $composer = null): CommandTester
    {
        if ($composer !== null) {
            file_put_contents($this->basePath . '/composer.json', json_encode($composer));
        }

        $command = new MakeCommandCommand();
        $command->setContainer(new AppContainer([
            'config' => new AppConfig([ 'base_path' => $this->basePath ]),
        ]));

        return new CommandTester($command);
    }

    public function testCreatesClassFromComposerNamespace()
    {
        $tester = $this->createTester([ 'autoload' => [ 'psr-4' => [ 'Acme\\' => 'src/Acme/' ] ] ]);

        $this->assertSame(0, $tester->execute([ 'name' => 'ImportNews', '--description' => "Import the feed's news" ]));

        $file = $this->basePath . '/src/Acme/Console/Command/ImportNewsCommand.php';
        $this->assertFileExists($file);

        $content = (string)file_get_contents($file);
        $this->assertStringContainsString('namespace Acme\\Console\\Command;', $content);
        $this->assertStringContainsString('class ImportNewsCommand extends AbstractCommand', $content);
        $this->assertStringContainsString("->setName('app:import-news')", $content);
        $this->assertStringContainsString("->setDescription('Import the feed\\'s news')", $content);

        $display = $tester->getDisplay();
        $this->assertStringContainsString('Created src/Acme/Console/Command/ImportNewsCommand.php', $display);
        $this->assertStringContainsString('"Acme\\\\Console\\\\Command\\\\ImportNewsCommand": true', $display);
    }

    public function testCommandNameAndNamespaceOptions()
    {
        $tester = $this->createTester();

        $this->assertSame(0, $tester->execute([
            'name'           => 'HTMLExportCommand',
            '--namespace'    => 'Foo\\Bar',
            '--command-name' => 'foo:export',
        ]));

        $file = $this->basePath . '/src/Foo/Bar/HTMLExportCommand.php';
        $this->assertFileExists($file);
        $this->assertStringContainsString("->setName('foo:export')", (string)file_get_contents($file));
    }

    public function testDefaultCommandNameIsKebabCase()
    {
        $tester = $this->createTester();
        $tester->execute([ 'name' => 'HTMLExport' ]);

        $file = $this->basePath . '/src/App/Console/Command/HTMLExportCommand.php';
        $this->assertStringContainsString("->setName('app:html-export')", (string)file_get_contents($file));
    }

    public function testExistingFileIsNotReplaced()
    {
        $tester = $this->createTester();
        $tester->execute([ 'name' => 'Foo' ]);

        $file = $this->basePath . '/src/App/Console/Command/FooCommand.php';
        file_put_contents($file, 'custom');

        $this->assertSame(1, $tester->execute([ 'name' => 'Foo' ]));
        $this->assertSame('custom', file_get_contents($file));
        $this->assertStringContainsString('already exists', $tester->getDisplay());
    }

    public function testInvalidNames()
    {
        $tester = $this->createTester();

        $this->assertSame(2, $tester->execute([ 'name' => 'bad-name' ], [ 'interactive' => false ]));
        $this->assertStringContainsString('Invalid name "bad-name"', $tester->getDisplay());

        $this->assertSame(2, $tester->execute([ 'name' => 'Foo', '--command-name' => 'Foo Bar' ]));
        $this->assertSame(2, $tester->execute([ 'name' => 'Foo', '--namespace' => 'Foo\\1Bar' ]));
    }

    public function testAsksForTheName()
    {
        $tester = $this->createTester();
        $tester->setInputs([ 'bad name', 'Sync' ]);

        $this->assertSame(0, $tester->execute([]));
        $this->assertFileExists($this->basePath . '/src/App/Console/Command/SyncCommand.php');
    }

    /**
     * @param  string $dir A folder.
     * @return void
     */
    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach ((array)scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }

        rmdir($dir);
    }
}
