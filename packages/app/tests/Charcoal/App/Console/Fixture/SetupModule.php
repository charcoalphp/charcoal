<?php

namespace Charcoal\Tests\App\Console\Fixture;

use Charcoal\App\Console\Command\ScriptProxyCommand;
use Charcoal\App\Module\ConsoleModuleInterface;
use Pimple\Container;

/**
 * A module whose scripts need a service it registers with a setup callback.
 */
class SetupModule implements ConsoleModuleInterface
{
    /**
     * @var integer
     */
    public static $setups = 0;

    public static function registerConsole(Container $container): void
    {
        $container->extend('console/scripts', function (array $scripts) {
            return array_merge($scripts, ScriptProxyCommand::routesFromConfig([
                'one' => [ 'ident' => 'charcoal/tests/app/console/fixture/options' ],
                'two' => [ 'ident' => 'charcoal/tests/app/console/fixture/options' ],
            ], 'setup'));
        });

        $container->extend('console/script-setups', function (array $setups) {
            $setups['setup'] = function (Container $container) {
                static::$setups++;
                $container['fixture/setup'] = 'registered';
            };
            return $setups;
        });
    }
}
