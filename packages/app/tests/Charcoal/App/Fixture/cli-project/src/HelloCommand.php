<?php

namespace Charcoal\Tests\App\Fixture\Cli;

use Charcoal\App\Console\Command\AbstractCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Registered from the project config (`console.commands`).
 */
class HelloCommand extends AbstractCommand
{
    protected function configure(): void
    {
        $this->setName('test:hello')
             ->setAliases([ 'test/shadowed' ])
             ->setDescription('Fixture command from the config');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('Hello from command in ' . $this->getBasePath());

        return 0;
    }
}
