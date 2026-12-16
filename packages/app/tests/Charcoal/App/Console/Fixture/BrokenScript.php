<?php

namespace Charcoal\Tests\App\Console\Fixture;

use Charcoal\App\Script\AbstractScript;
use Pimple\Container;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * A script that cannot be created (like one missing a service).
 */
class BrokenScript extends AbstractScript
{
    protected function setDependencies(Container $container)
    {
        throw new RuntimeException('Missing service');
    }

    public function run(RequestInterface $request, ResponseInterface $response)
    {
        return $response;
    }
}
