<?php

namespace Charcoal\Tests\App\Fixture\Cli;

use Charcoal\App\Script\AbstractScript;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Uses `-h` for its own `--hard` option (as `attachment:cleanup` does).
 */
class HardScript extends AbstractScript
{
    public function defaultArguments()
    {
        $arguments = parent::defaultArguments();
        unset($arguments['help']);

        $arguments['hard'] = [
            'prefix'      => 'h',
            'longPrefix'  => 'hard',
            'noValue'     => true,
            'description' => 'Delete for good.',
        ];

        return $arguments;
    }

    public function run(RequestInterface $request, ResponseInterface $response)
    {
        $this->climate()->out('hard=' . ($this->climate()->arguments->defined('hard') ? 'yes' : 'no'));

        return $response;
    }
}
