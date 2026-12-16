<?php

namespace Charcoal\App\ServiceProvider;

use Charcoal\App\Console\Command\AboutCommand;
use Charcoal\App\Console\Command\ConfigShowCommand;
use Charcoal\App\Console\Command\MakeCommandCommand;
use Charcoal\App\Console\Command\RouteListCommand;
use Charcoal\App\Console\Command\ScriptProxyCommand;
use Pimple\Container;
use Pimple\ServiceProviderInterface;

/**
 * Console Service Provider
 *
 * Defines the services read by `Charcoal\App\Console\Application`:
 *
 * - `console/commands`: the commands added by service providers
 *   (starts with the app commands: `about`, `config:show`, `route:list`, `make:command`);
 * - `console/scripts`: the legacy scripts shown as commands;
 * - `console/script-setups`: callbacks that prepare a container before
 *   a script is created to read its arguments (for the help);
 * - `console/routes`: the routes shown by `route:list`.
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
            return [
                AboutCommand::class,
                ConfigShowCommand::class,
                MakeCommandCommand::class,
                RouteListCommand::class,
            ];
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

        /**
         * The template, action and script routes shown by `route:list`.
         *
         * Starts with the app's `routes`. Modules add their own
         * (see `Charcoal\App\Module\ConsoleModuleInterface`), with
         * {@see RouteListCommand::routesFromConfig()}.
         *
         * @return array<int, array<string, mixed>>
         */
        $container['console/routes'] = function (Container $container) {
            return RouteListCommand::routesFromConfig(($container['config']['routes'] ?? []));
        };
    }
}
