<?php

namespace Charcoal\Tests\Admin\Console\Command;

use Charcoal\Admin\Console\Command\CacheClearCommand;
use Charcoal\App\AppConfig;
use Charcoal\Tests\AbstractTestCase;
use Pimple\Container;
use Stash\Pool;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @covers \Charcoal\Admin\Console\Command\CacheClearCommand
 */
class CacheClearCommandTest extends AbstractTestCase
{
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
        $this->basePath = sys_get_temp_dir() . '/charcoal-cache-clear-' . uniqid();
        mkdir($this->basePath . '/www', 0777, true);
        mkdir($this->basePath . '/cache/twig/ab', 0777, true);
        file_put_contents($this->basePath . '/cache/twig/ab/template.php', '<?php');
        file_put_contents($this->basePath . '/www/index.php', '<?php');

        $basePath  = $this->basePath;
        $container = new Container();
        $container['config'] = function () use ($basePath) {
            return new AppConfig([
                'base_path'   => $basePath,
                'public_path' => $basePath . '/www',
            ]);
        };
        $container['cache'] = function () {
            return new Pool();
        };
        $container['view/twig/cache'] = '../cache/twig';
        $container['view/mustache/cache'] = null;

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
     * @param  array $input The command input.
     * @return CommandTester
     */
    private function runCommand(array $input = []): CommandTester
    {
        $command = new CacheClearCommand();
        $command->setContainer($this->container);

        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }

    /**
     * @param  string $key   The item key.
     * @param  string $value The item value.
     * @return void
     */
    private function addItem(string $key, string $value = 'x'): void
    {
        $pool = $this->container['cache'];
        $pool->save($pool->getItem($key)->set($value));
    }

    /**
     * @param  string $key The item key.
     * @return boolean
     */
    private function hasItem(string $key): bool
    {
        return $this->container['cache']->getItem($key)->isHit();
    }

    /**
     * @return void
     */
    public function testClearsPoolAndTemplatesByDefault()
    {
        $this->addItem('object/foo');

        $tester = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertFalse($this->hasItem('object/foo'));
        $this->assertDirectoryExists($this->basePath . '/cache/twig');
        $this->assertDirectoryDoesNotExist($this->basePath . '/cache/twig/ab');
        $this->assertFileExists($this->basePath . '/www/index.php');

        $display = $tester->getDisplay();
        $this->assertStringContainsString('Cleared the cache pool', $display);
        $this->assertStringContainsString('Cleared the Twig cache', $display);
        $this->assertStringNotContainsString('Mustache', $display);
        $this->assertStringContainsString('Ephemeral driver', $display);
    }

    /**
     * @return void
     */
    public function testClearsOnlyTheGivenTypes()
    {
        $this->addItem('request/foo');
        $this->addItem('template/foo');
        $this->addItem('object/foo');

        $tester = $this->runCommand([ 'types' => [ 'pages' ] ]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertFalse($this->hasItem('request/foo'));
        $this->assertFalse($this->hasItem('template/foo'));
        $this->assertTrue($this->hasItem('object/foo'));
        $this->assertFileExists($this->basePath . '/cache/twig/ab/template.php');
    }

    /**
     * @return void
     */
    public function testPurge()
    {
        $this->addItem('object/foo');

        $tester = $this->runCommand([ '--purge' => true ]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Purged expired items', $tester->getDisplay());
        $this->assertTrue($this->hasItem('object/foo'));
    }

    /**
     * @return void
     */
    public function testInvalidInput()
    {
        $tester = $this->runCommand([ 'types' => [ 'foo' ] ]);
        $this->assertSame(2, $tester->getStatusCode());
        $this->assertStringContainsString('Unknown cache type "foo"', $tester->getDisplay());

        $tester = $this->runCommand([ 'types' => [ 'pages' ], '--purge' => true ]);
        $this->assertSame(2, $tester->getStatusCode());
    }

    /**
     * @return void
     */
    public function testRefusesToEmptyThePublicPath()
    {
        $this->container['view/twig/cache'] = '.';

        $tester = $this->runCommand([ 'types' => [ 'twig' ] ]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('is not a cache folder', $tester->getDisplay());
        $this->assertFileExists($this->basePath . '/www/index.php');
    }
}
