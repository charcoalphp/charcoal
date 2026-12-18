<?php

namespace Charcoal\Tests\App\Fixture\Cli;

use Charcoal\App\Script\AbstractScript;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class FailScript extends AbstractScript
{
    public function run(RequestInterface $request, ResponseInterface $response)
    {
        throw new RuntimeException('Fixture failure');
    }
}
