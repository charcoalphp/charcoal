<?php

namespace Charcoal\Tests\App\Console\Fixture;

use Charcoal\App\Console\Command\AbstractCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class FooCommand extends AbstractCommand
{
    protected function configure(): void
    {
        $this->setName('fixture:foo')
             ->setAliases([ 'fixture/foo' ]);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('Foo');

        return 0;
    }
}
