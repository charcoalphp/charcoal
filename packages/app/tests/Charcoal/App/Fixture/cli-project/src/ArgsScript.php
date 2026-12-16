<?php

namespace Charcoal\Tests\App\Fixture\Cli;

use Charcoal\App\Script\AbstractScript;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Prints the route it was called with and its parsed arguments.
 */
class ArgsScript extends AbstractScript
{
    public function defaultArguments()
    {
        return array_merge(parent::defaultArguments(), [
            'name' => [
                'longPrefix'  => 'name',
                'description' => 'Who to greet.',
                'defaultValue' => 'world',
            ],
        ]);
    }

    public function run(RequestInterface $request, ResponseInterface $response)
    {
        $this->climate()->out('route=' . $_SERVER['argv'][1]);
        $this->climate()->out('Hello ' . $this->climate()->arguments->get('name'));

        return $response;
    }
}
