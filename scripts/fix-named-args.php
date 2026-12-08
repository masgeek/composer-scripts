#!/usr/bin/env php
<?php

/**
 * Rewrites positional arguments to named arguments for PHPStan `namedArguments.required` errors.
 *
 *   php vendor/masgeek/composer-scripts/scripts/fix-named-args.php --dry-run
 *
 * Run with --help for options.
 */

$autoloaders = [
    __DIR__ . '/../vendor/autoload.php',      // this repository
    __DIR__ . '/../../../autoload.php',       // installed as vendor/masgeek/composer-scripts
];

foreach ($autoloaders as $autoloader) {
    if (is_file($autoloader)) {
        require $autoloader;

        break;
    }
}

if (!class_exists(Masgeek\ComposerScripts\NamedArgs\Command::class)) {
    fwrite(STDERR, "Composer autoloader not found; run composer install first.\n");
    exit(2);
}

exit((new Masgeek\ComposerScripts\NamedArgs\Command())->run(array_slice($argv, 1)));
