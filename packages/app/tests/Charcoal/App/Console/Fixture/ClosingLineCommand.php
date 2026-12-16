<?php

namespace Charcoal\Tests\App\Console\Fixture;

use Charcoal\App\Console\Command\AbstractCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows the closing line. `--fail` exits with 1, `--nested` runs itself once more,
 * `--wait` waits as for an answer, then restarts the closing line's time.
 */
class ClosingLineCommand extends AbstractCommand
{
    protected function configure(): void
    {
        $this->setName('fixture:closing')
             ->addOption('fail', null, InputOption::VALUE_NONE)
             ->addOption('nested', null, InputOption::VALUE_NONE)
             ->addOption('wait', null, InputOption::VALUE_NONE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('wait')) {
            // Stands for the time spent waiting for answers.
            usleep(1100000);
            $this->restartClosingTimer();
        }

        $output->writeln('Working');

        if ($input->getOption('nested')) {
            $this->getApplication()->find('fixture:closing')->run(new ArrayInput([]), $output);
        }

        return $input->getOption('fail') ? 1 : 0;
    }

    protected function showsClosingLine(): bool
    {
        return true;
    }
}
