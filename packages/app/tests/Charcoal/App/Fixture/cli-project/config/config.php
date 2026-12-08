<?php

$this->merge([
    'routes' => [
        'scripts' => [
            'test/hello' => [
                'ident' => 'charcoal/tests/app/fixture/cli/hello',
            ],
            'test/fail' => [
                'ident' => 'charcoal/tests/app/fixture/cli/fail',
            ],
            // Available as `fixture:args`, with `test:args` as an alias.
            'test/args' => [
                'ident'       => 'charcoal/tests/app/fixture/cli/args',
                'command'     => 'fixture:args',
                'description' => 'Fixture script with arguments',
            ],
            // Also an alias of `test:hello`: the console command wins.
            'test/shadowed' => [
                'ident' => 'charcoal/tests/app/fixture/cli/hello',
            ],
        ],
    ],
    'console' => [
        'commands' => [
            \Charcoal\Tests\App\Fixture\Cli\HelloCommand::class,
        ],
    ],
    'service_providers' => [
        \Charcoal\Tests\App\Fixture\Cli\FixtureServiceProvider::class => [],
    ],
]);
