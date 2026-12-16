<?php

namespace Charcoal\Tests\App\Fixture\Cli;

use Charcoal\App\Console\Command\AbstractCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Registered from {@see FixtureServiceProvider}.
 */
class ProviderCommand extends AbstractCommand
{
    protected function configure(): void
    {
        $this->setName('test:provider')
             ->setDescription('Fixture command from a service provider');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->writeError($output, 'Provider command failed');

        return 3;
    }
}
