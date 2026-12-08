<?php

namespace Charcoal\App\ServiceProvider;

use Pimple\Container;
use Pimple\ServiceProviderInterface;

/**
 * Console Service Provider
 *
 * Defines `console/commands`, the commands added by service providers
 * to `Charcoal\App\Console\Application`.
 *
 * A package adds its commands from its own service provider:
 *
 * ```php
 * $container->extend('console/commands', function (array $commands, Container $container) {
 *     $commands[] = MyCommand::class;
 *     return $commands;
 * });
 * ```
 *
 * Projects can also list commands in their config, under `console.commands`.
 */
class ConsoleServiceProvider implements ServiceProviderInterface
{
    /**
     * @param  Container $container A service container.
     * @return void
     */
    public function register(Container $container)
    {
        /**
         * Class names (or command instances) to add to the console application.
         *
         * @return array<string|\Symfony\Component\Console\Command\Command>
         */
        $container['console/commands'] = function () {
            return [];
        };
    }
}
