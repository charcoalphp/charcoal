<?php

namespace Charcoal\Tests\App\Fixture\Cli;

use Pimple\Container;
use Pimple\ServiceProviderInterface;

class FixtureServiceProvider implements ServiceProviderInterface
{
    public function register(Container $container)
    {
        $container->extend('console/commands', function (array $commands) {
            $commands[] = ProviderCommand::class;
            return $commands;
        });
    }
}
