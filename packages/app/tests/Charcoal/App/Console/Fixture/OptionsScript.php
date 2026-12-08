<?php

namespace Charcoal\Tests\App\Console\Fixture;

use Charcoal\App\Script\AbstractScript;
use Pimple\Container;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A script with options. Counts how many times it is created.
 */
class OptionsScript extends AbstractScript
{
    /**
     * @var integer
     */
    public static $created = 0;

    /**
     * @var string|null The `fixture/setup` service, if a setup registered it.
     */
    public static $setup;

    protected function setDependencies(Container $container)
    {
        static::$created++;
        static::$setup = ($container['fixture/setup'] ?? null);
    }

    protected function init()
    {
        parent::init();

        // Arguments added in `init()` are read too.
        $this->addArgument('late', [
            'longPrefix'  => 'late',
            'description' => 'Added in init().',
        ]);
    }

    public function defaultArguments()
    {
        return array_merge(parent::defaultArguments(), [
            'name' => [
                'prefix'      => 'n',
                'longPrefix'  => 'name',
                'description' => 'The name.',
            ],
        ]);
    }

    public function run(RequestInterface $request, ResponseInterface $response)
    {
        return $response;
    }
}
