<?php

namespace Charcoal\Tests\App\Console\Fixture;

use Charcoal\App\Console\Command\AbstractCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class BarCommand extends AbstractCommand
{
    protected function configure(): void
    {
        $this->setName('fixture:bar')
             ->setAliases([ 'fixture/bar' ]);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('Bar');

        return 0;
    }
}
