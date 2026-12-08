<?php

namespace Charcoal\Tests\App\Console\Fixture;

use Charcoal\App\Console\Command\AbstractCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints the values of the AbstractCommand helpers.
 */
class HelperCommand extends AbstractCommand
{
    protected function configure(): void
    {
        $this->setName('fixture:helper');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->startTimer();

        $output->writeln('base=' . $this->getBasePath('config/'));
        $output->writeln('public=' . $this->getPublicPath());
        $output->writeln('logger=' . get_class($this->getLogger()));
        $output->writeln('time=' . $this->formatElapsedTime());
        $this->writeError($output, 'Oops');

        return 1;
    }
}
