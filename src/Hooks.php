<?php

namespace Masgeek\ComposerScripts;

use Composer\Script\Event;
use RuntimeException;

/**
 * Installs a git pre-commit hook that runs the project's quality scripts.
 *
 *   composer hooks:install               # write .git/hooks/pre-commit
 *   composer hooks:install -- --force    # replace a hook this package did not write
 */
class Hooks
{
    private const MARKER = '# managed by masgeek/composer-scripts';

    private const SCRIPT = <<<'SH'
#!/bin/sh
# managed by masgeek/composer-scripts
composer pint:check || exit 1
composer phpstan:diff || exit 1
SH;

    public static function install(Event $event): void
    {
        $dir = trim((string) shell_exec('git rev-parse --git-path hooks 2>&1'));

        if ($dir === '' || str_starts_with($dir, 'fatal:') || !is_dir(dirname($dir))) {
            throw new RuntimeException('Not inside a git repository.');
        }

        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create hooks directory: {$dir}");
        }

        $path = $dir . DIRECTORY_SEPARATOR . 'pre-commit';
        $force = in_array('--force', $event->getArguments(), true);

        if (is_file($path) && !$force && !str_contains((string) file_get_contents($path), self::MARKER)) {
            throw new RuntimeException("{$path} already exists and was not created by this package; use -- --force to replace it.");
        }

        if (@file_put_contents($path, self::SCRIPT . "\n") === false) {
            throw new RuntimeException("Cannot write the pre-commit hook: {$path}. Check the file and directory permissions.");
        }

        if (!@chmod($path, 0755)) {
            throw new RuntimeException("Wrote {$path} but could not make it executable, so git will not run it. Run: chmod +x {$path}");
        }

        $event->getIO()->write("<info>Installed pre-commit hook: {$path}</info>");
    }
}
