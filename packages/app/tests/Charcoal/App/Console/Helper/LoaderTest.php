<?php

namespace Charcoal\Tests\App\Console\Helper;

use Charcoal\App\Console\Helper\Loader;
use Charcoal\Tests\AbstractTestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @covers \Charcoal\App\Console\Helper\Loader
 */
class LoaderTest extends AbstractTestCase
{
    /**
     * @return void
     */
    public function testWritesNothingWhenNotDecorated(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, false);
        $loader = new Loader($output, 'Reading metadata');

        $loader->start();
        $loader->tick();
        $loader->stop();

        $this->assertFalse($loader->isEnabled());
        $this->assertSame('', $output->fetch());
    }

    /**
     * @return void
     */
    public function testWritesNothingWhenQuiet(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_QUIET, true);
        $loader = new Loader($output, 'Reading metadata');

        $loader->start();
        $loader->stop();

        $this->assertFalse($loader->isEnabled());
        $this->assertSame('', $output->fetch());
    }

    /**
     * @return void
     */
    public function testDrawsAndClearsTheLine(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $loader = new Loader($output, 'Reading metadata');

        $loader->start();
        $loader->stop();

        $text = $output->fetch();
        $this->assertStringContainsString('⠋', $text);
        $this->assertStringContainsString('Reading metadata…', $text);
        $this->assertStringEndsWith("\r\033[2K", $text);
    }

    /**
     * @return void
     */
    public function testUsesAsciiWithoutUnicode(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $loader = new Loader($output, 'Reading metadata', false);

        $loader->start();

        $text = $output->fetch();
        $this->assertStringContainsString(' - Reading metadata...', $this->stripAnsi($text));
    }

    /**
     * @return void
     */
    public function testTickMovesTheSpinnerAfterTheInterval(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $loader = new Loader($output, 'Working', false);

        $loader->start();
        $output->fetch();

        // Too soon: no new frame.
        $loader->tick();
        $this->assertSame('', $output->fetch());

        usleep(90000);
        $loader->tick();
        $this->assertStringContainsString(' \\ Working...', $this->stripAnsi($output->fetch()));
    }

    /**
     * @param  string $text Output with ANSI codes.
     * @return string
     */
    private function stripAnsi(string $text): string
    {
        return (string)preg_replace('/\033\[[0-9;]*[A-Za-z]|\r/', '', $text);
    }
}
