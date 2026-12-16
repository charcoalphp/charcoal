<?php

namespace Charcoal\Tests\App\Console\Fixture;

use Charcoal\App\Console\Command\ScriptProxyCommand;
use Charcoal\App\Module\ConsoleModuleInterface;
use Pimple\Container;

/**
 * A module that adds scripts to the console (resolved from `modules`).
 */
class ScriptsModule implements ConsoleModuleInterface
{
    public static function registerConsole(Container $container): void
    {
        $container->extend('console/scripts', function (array $scripts) {
            return array_merge($scripts, ScriptProxyCommand::routesFromConfig([
                'thing/run' => [ 'ident' => 'fixture/script/thing' ],
            ], 'module'));
        });
    }
}
