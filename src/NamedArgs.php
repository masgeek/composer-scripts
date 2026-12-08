<?php

namespace Masgeek\ComposerScripts;

use Composer\Script\Event;
use Masgeek\ComposerScripts\Support\Runner;

/**
 * Composer script callback for the PHPStan-driven named-arguments fixer.
 *
 *   composer fix:named-args                      # fix every namedArguments.required error
 *   composer fix:named-args -- --dry-run         # report only
 *   composer fix:named-args -- --path=app/Http   # limit to a path
 *
 * Requires the `namedArgs` error formatter and a rule that emits metadata; see README.
 */
class NamedArgs
{
    public static function fix(Event $event): void
    {
        $script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'fix-named-args.php';
        $php = escapeshellarg(PHP_BINARY);

        Runner::run($event, [$php . ' ' . escapeshellarg($script) . Runner::args($event)]);
    }
}
