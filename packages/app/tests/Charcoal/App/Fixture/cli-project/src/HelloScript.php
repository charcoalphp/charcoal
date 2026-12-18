<?php

namespace Charcoal\Tests\App\Fixture\Cli;

use Charcoal\App\Script\AbstractScript;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class HelloScript extends AbstractScript
{
    public function run(RequestInterface $request, ResponseInterface $response)
    {
        $this->climate()->out('Hello from ' . getcwd());

        return $response;
    }
}
