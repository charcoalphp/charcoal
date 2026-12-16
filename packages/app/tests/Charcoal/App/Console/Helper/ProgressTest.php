<?php

namespace Charcoal\Tests\App\Console\Helper;

use Charcoal\App\Console\Helper\Progress;
use Charcoal\Tests\AbstractTestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @covers \Charcoal\App\Console\Helper\Progress
 */
class ProgressTest extends AbstractTestCase
{
    /**
     * @param  Progress $progress A progress bar.
     * @return string The bar without its tags.
     */
    private function plainBar(Progress $progress): string
    {
        $formatter = new OutputFormatter(false);

        return $formatter->format($progress->bar());
    }

    /**
     * @return void
     */
    public function testWritesNothingWhenNotDecorated(): void
    {
        $output   = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, false);
        $progress = new Progress($output, 'Syncing tables', 3);

        $progress->start();
        $progress->advance();
        $progress->clear();
        $progress->stop();

        $this->assertFalse($progress->isEnabled());
        $this->assertSame('', $output->fetch());
    }

    /**
     * @return void
     */
    public function testWritesNothingWhenQuiet(): void
    {
        $output   = new BufferedOutput(OutputInterface::VERBOSITY_QUIET, true);
        $progress = new Progress($output, 'Syncing tables', 3);

        $progress->start();
        $progress->advance();
        $progress->stop();

        $this->assertFalse($progress->isEnabled());
        $this->assertSame('', $output->fetch());
    }

    /**
     * @return void
     */
    public function testDrawsCountAndDetail(): void
    {
        $output   = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $progress = new Progress($output, 'Syncing tables', 4);

        $progress->start();
        $progress->setDetail('charcoal_users');
        $progress->advance();
        $progress->stop();

        $text = $output->fetch();
        $this->assertStringContainsString('Syncing tables', $text);
        $this->assertStringContainsString('0/4', $text);
        $this->assertStringContainsString('1/4', $text);
        $this->assertStringContainsString('charcoal_users', $text);
        $this->assertStringContainsString('🚂', $text);
        $this->assertStringEndsWith("\r\033[2K", $text);
    }

    /**
     * @return void
     */
    public function testBarKeepsItsWidth(): void
    {
        $output   = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $progress = new Progress($output, 'Syncing tables', 3);

        $this->assertSame('🚂' . str_repeat('─', 22), $this->plainBar($progress));

        $progress->advance(2);
        $this->assertSame(str_repeat('━', 14) . '🚂' . str_repeat('─', 8), $this->plainBar($progress));

        // Never past the end.
        $progress->advance(5);
        $this->assertSame(3, $progress->getCurrent());
        $this->assertSame(str_repeat('━', 22) . '🚂', $this->plainBar($progress));
    }

    /**
     * @return void
     */
    public function testAsciiBar(): void
    {
        $output   = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $progress = new Progress($output, 'Syncing tables', 2, false);

        $progress->advance();
        $this->assertSame(str_repeat('=', 11) . '>' . str_repeat('-', 12), $this->plainBar($progress));
    }
}
