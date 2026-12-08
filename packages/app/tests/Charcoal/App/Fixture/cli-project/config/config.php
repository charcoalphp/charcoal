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
        ],
    ],
]);
