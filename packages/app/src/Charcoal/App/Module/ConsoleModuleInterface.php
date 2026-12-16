<?php

namespace Charcoal\App\Module;

use Pimple\Container;

/**
 * A module that adds commands or scripts to the console.
 *
 * Modules are only set up when the Slim app runs, which the console does not do.
 * This hook lets a module register its console services without being set up.
 *
 * The console application calls it once, before reading the console services.
 * Implementations should only extend lazy services:
 *
 * ```php
 * public static function registerConsole(Container $container): void
 * {
 *     $container->extend('console/commands', function (array $commands) {
 *         $commands[] = MyCommand::class;
 *         return $commands;
 *     });
 *
 *     $container->extend('console/script-setups', function (array $setups) {
 *         $setups['my-module'] = function (Container $container) {
 *             $container->register(new MyModuleServiceProvider());
 *         };
 *         return $setups;
 *     });
 * }
 * ```
 */
interface ConsoleModuleInterface
{
    /**
     * Add the module's commands (`console/commands`) and scripts (`console/scripts`).
     *
     * If the module's scripts need services that the module registers in `setUp()`,
     * add a callback to `console/script-setups`, keyed by the scripts' route prefix.
     * It is called before one of those scripts is created to read its arguments.
     *
     * @param  Container $container The application container.
     * @return void
     */
    public static function registerConsole(Container $container): void;
}
