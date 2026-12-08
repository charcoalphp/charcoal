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
 * }
 * ```
 */
interface ConsoleModuleInterface
{
    /**
     * Add the module's commands (`console/commands`) and scripts (`console/scripts`).
     *
     * @param  Container $container The application container.
     * @return void
     */
    public static function registerConsole(Container $container): void;
}
