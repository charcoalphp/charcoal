<?php

// Loads the real autoloader, then the fixture classes.
// The CLI resolves this project's base path from this file's location.
$candidates = [
    // Monorepo: <root>/vendor
    dirname(__DIR__, 8) . '/vendor/autoload.php',
    // Standalone package: packages/app/vendor
    dirname(__DIR__, 6) . '/vendor/autoload.php',
];

foreach ($candidates as $candidate) {
    if (file_exists($candidate)) {
        $autoloader = require $candidate;
        $autoloader->addPsr4('Charcoal\\Tests\\App\\Fixture\\Cli\\', dirname(__DIR__) . '/src');

        return $autoloader;
    }
}

throw new RuntimeException('Composer autoloader not found for the CLI fixture.');
