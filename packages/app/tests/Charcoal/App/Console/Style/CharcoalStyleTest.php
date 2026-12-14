<?php

namespace Charcoal\Tests\App\Console\Style;

use Charcoal\App\Console\Helper\Loader;
use Charcoal\App\Console\Helper\Progress;
use Charcoal\App\Console\Style\CharcoalStyle;
use Charcoal\Tests\AbstractTestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @covers \Charcoal\App\Console\Style\CharcoalStyle
 */
class CharcoalStyleTest extends AbstractTestCase
{
    /**
     * @return void
     */
    public function testRegistersStyles(): void
    {
        $output = new BufferedOutput();
        new CharcoalStyle(new ArrayInput([]), $output);

        $this->assertTrue($output->getFormatter()->hasStyle('flame'));
        $this->assertTrue($output->getFormatter()->hasStyle('muted'));
    }

    /**
     * @return void
     */
    public function testTagsArePlainWithoutDecoration(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, false);
        $io     = new CharcoalStyle(new ArrayInput([]), $output);

        $io->writeln('<flame>Charcoal</flame> <muted>v1</muted>');

        $this->assertSame("Charcoal v1\n", $output->fetch());
    }

    /**
     * @return void
     */
    public function testDone(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, false);
        $io     = new CharcoalStyle(new ArrayInput([]), $output);

        $io->done('1.24 s');

        $this->assertMatchesRegularExpression('/^ (✔|OK) Done in 1\.24 s\n$/u', $output->fetch());
    }

    /**
     * @return void
     */
    public function testLoaderReturnsTheResult(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, false);
        $io     = new CharcoalStyle(new ArrayInput([]), $output);

        $result = $io->loader('Working', function (Loader $loader): string {
            $loader->tick();

            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertSame('', $output->fetch());
    }

    /**
     * @return void
     */
    public function testLoaderIsClearedOnError(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $io     = new CharcoalStyle(new ArrayInput([]), $output);

        try {
            $io->loader('Working', function (): void {
                throw new RuntimeException('Failed');
            });
            $this->fail('The exception should be thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Failed', $e->getMessage());
        }

        $this->assertStringEndsWith("\r\033[2K", $output->fetch());
    }

    /**
     * @return void
     */
    public function testProgressReturnsTheResultAndClears(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $io     = new CharcoalStyle(new ArrayInput([]), $output);

        $result = $io->progress('Working', 2, function (Progress $progress): int {
            $progress->advance(2);

            return $progress->getCurrent();
        });

        $this->assertSame(2, $result);
        $this->assertStringEndsWith("\r\033[2K", $output->fetch());
    }
}
