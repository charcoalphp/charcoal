<?php

namespace Charcoal\App\ServiceProvider;

use Charcoal\App\Console\Command\ScriptProxyCommand;
use Pimple\Container;
use Pimple\ServiceProviderInterface;

/**
 * Console Service Provider
 *
 * Defines the services read by `Charcoal\App\Console\Application`:
 *
 * - `console/commands`: the commands added by service providers;
 * - `console/scripts`: the legacy scripts shown as commands;
 * - `console/script-setups`: callbacks that prepare a container before
 *   a script is created to read its arguments (for the help).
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

        /**
         * Legacy script configs, keyed by route (for example `admin/user/create`).
         *
         * Starts with the app's `routes.scripts`. Modules add their own
         * (see `Charcoal\App\Module\ConsoleModuleInterface`).
         *
         * @return array<string, array|\ArrayAccess>
         */
        $container['console/scripts'] = function (Container $container) {
            return ScriptProxyCommand::routesFromConfig(($container['config']['routes.scripts'] ?? []));
        };

        /**
         * Callbacks that register the services a module's scripts need, keyed by route prefix
         * (for example `admin`). A callback receives the container the script is created with.
         *
         * The console reads a script's arguments by creating the script, without setting up
         * its module. Each callback runs at most once, before the first script under its prefix
         * is created. The container is not the one scripts run with.
         *
         * @return array<string, callable(\Pimple\Container): void>
         */
        $container['console/script-setups'] = function () {
            return [];
        };
    }
}
