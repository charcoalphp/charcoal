<?php

namespace Charcoal\Tests\App\Console\Fixture;

use Charcoal\App\Console\Command\AbstractCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Replaces the `foo/bar` script, under the name `nice:name`.
 */
class OldNamesCommand extends AbstractCommand
{
    protected function configure(): void
    {
        $this->setName('nice:name')
             ->setDescription('Replaces a script');
    }

    public function getOldNames(): array
    {
        return [ 'foo/bar', 'foo:bar' ];
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('Ran ' . $this->getName());

        return 0;
    }
}
