<?php

namespace Masgeek\ComposerScripts;

use Composer\Script\Event;
use RuntimeException;
use Masgeek\ComposerScripts\Support\Runner;

/**
 * Composer script callback for the PHPStan-driven named-arguments fixer.
 *
 *   composer fix:named-args                      # fix every namedArguments.required error
 *   composer fix:named-args -- --dry-run         # report only
 *   composer fix:named-args -- --path=app/Http   # limit to a path
 *
 *   composer fix:all                             # named-args fix, then phpstan --fix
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

    /**
     * Named-args fix, then `phpstan analyse --fix`.
     *
     * Extra arguments go to the named-args fixer only. If it leaves calls for manual review the
     * PHPStan fix still runs, and the script fails at the end so the leftovers are not missed.
     */
    public static function all(Event $event): void
    {
        $failure = null;

        try {
            static::fix($event);
        } catch (RuntimeException $e) {
            $failure = $e;
        }

        CodeQuality::analyseFix(new Event(
            $event->getName(),
            $event->getComposer(),
            $event->getIO(),
            $event->isDevMode(),
        ));

        if ($failure !== null) {
            throw $failure;
        }
    }
}
