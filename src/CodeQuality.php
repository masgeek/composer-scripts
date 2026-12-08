<?php

namespace Masgeek\ComposerScripts;

use Composer\Script\Event;
use Masgeek\ComposerScripts\Support\Runner;
use RuntimeException;

/**
 * Composer script callbacks for code quality tools (Pint + PHPStan + SonarQube).
 *
 * All commands accept extra arguments passed after `--`:
 *
 *   composer pint:fix -- app/Http             # fix only that directory
 *   composer phpstan:analyse -- --level=8        # pass extra PHPStan flags
 *   composer phpstan:analyse -- --memory-limit=1G  # or set PHPSTAN_MEMORY_LIMIT=1G (default 256M)
 *   composer sonar -- -Dsonar.branch.name=dev # extra sonar-scanner flags
 *
 * Usage in composer.json:
 *
 *   "pint:fix":     "Masgeek\\ComposerScripts\\CodeQuality::pintFix",
 *   "pint:fix:all": "Masgeek\\ComposerScripts\\CodeQuality::pintFixAll",
 *   "pint:check":   "Masgeek\\ComposerScripts\\CodeQuality::pintCheck",
 *   "pint:repair":  "Masgeek\\ComposerScripts\\CodeQuality::pintRepair",
 *   "phpstan:analyse": "Masgeek\\ComposerScripts\\CodeQuality::analyse",
 *   "phpstan:fix": "Masgeek\\ComposerScripts\\CodeQuality::analyseFix",
 *   "qa": "Masgeek\\ComposerScripts\\CodeQuality::all",
 *   "phpstan:baseline": "Masgeek\\ComposerScripts\\CodeQuality::baseline",
 *   "phpstan:diff": "Masgeek\\ComposerScripts\\CodeQuality::diff",
 *   "rector:fix": "Masgeek\\ComposerScripts\\CodeQuality::rectorFix",
 *   "rector:check": "Masgeek\\ComposerScripts\\CodeQuality::rectorCheck",
 *   "php:compat": "Masgeek\\ComposerScripts\\CodeQuality::phpCompat",
 *   "sonar":        "Masgeek\\ComposerScripts\\CodeQuality::sonar",
 */
class CodeQuality
{
    /** Fix only dirty (git-changed) files with Pint. Extra args are appended. */
    public static function pintFix(Event $event): void
    {
        $pint = Runner::requireBin($event, 'pint', 'laravel/pint');
        Runner::run($event, ["{$pint} --dirty" . Runner::args($event)]);
    }

    /** Fix all files with Pint. Extra args are appended (e.g. a path to limit scope). */
    public static function pintFixAll(Event $event): void
    {
        $pint = Runner::requireBin($event, 'pint', 'laravel/pint');
        Runner::run($event, ["{$pint}" . Runner::args($event)]);
    }

    /** Check formatting without making changes (non-zero exit on violations). */
    public static function pintCheck(Event $event): void
    {
        $pint = Runner::requireBin($event, 'pint', 'laravel/pint');
        Runner::run($event, ["{$pint} --test" . Runner::args($event)]);
    }

    /** Repair files that Pint could not auto-fix via --test. */
    public static function pintRepair(Event $event): void
    {
        $pint = Runner::requireBin($event, 'pint', 'laravel/pint');
        Runner::run($event, ["{$pint} --repair" . Runner::args($event)]);
    }

    /** Run PHPStan static analysis. Extra args are appended. */
    public static function analyse(Event $event): void
    {
        $phpstan = Runner::requireBin($event, 'phpstan', 'phpstan/phpstan');
        Runner::run($event, ["{$phpstan} analyse" . static::memoryLimit($event) . Runner::args($event)]);
    }

    /** Run PHPStan with --fix to apply auto-fixable errors (experimental). Extra args are appended. */
    public static function analyseFix(Event $event): void
    {
        $phpstan = Runner::requireBin($event, 'phpstan', 'phpstan/phpstan');
        Runner::run($event, ["{$phpstan} analyse --fix" . static::memoryLimit($event) . Runner::args($event)]);
    }

    /**
     * PHPStan memory limit flag: an explicit `--memory-limit` in the extra arguments wins,
     * then the PHPSTAN_MEMORY_LIMIT environment variable, then 256M.
     */
    private static function memoryLimit(Event $event): string
    {
        foreach ($event->getArguments() as $arg) {
            if (str_starts_with($arg, '--memory-limit')) {
                return '';
            }
        }

        $limit = getenv('PHPSTAN_MEMORY_LIMIT');

        return ' --memory-limit=' . ($limit !== false && $limit !== '' ? $limit : '256M');
    }

    /** Write PHPStan's current errors to a baseline file. Extra args are appended. */
    public static function baseline(Event $event): void
    {
        $phpstan = Runner::requireBin($event, 'phpstan', 'phpstan/phpstan');
        Runner::run($event, ["{$phpstan} analyse --generate-baseline" . static::memoryLimit($event) . Runner::args($event)]);
    }

    /**
     * Analyse only PHP files changed since a base ref (plus untracked files).
     *
     *   composer phpstan:diff                      # vs HEAD (uncommitted work)
     *   composer phpstan:diff -- --base=origin/develop
     *
     * `--base=REF` is consumed here; remaining arguments go to PHPStan.
     */
    public static function diff(Event $event): void
    {
        $base = 'HEAD';
        $explicitBase = false;
        $rest = [];

        foreach ($event->getArguments() as $arg) {
            if (str_starts_with($arg, '--base=')) {
                $base = substr($arg, 7);
                $explicitBase = true;
            } else {
                $rest[] = $arg;
            }
        }

        $files = static::changedPhpFiles($base, $explicitBase);

        if ($files === []) {
            $event->getIO()->write('<info>No changed PHP files to analyse.</info>');

            return;
        }

        $phpstan = Runner::requireBin($event, 'phpstan', 'phpstan/phpstan');
        $paths = implode(' ', array_map('escapeshellarg', $files));
        $extra = $rest ? ' ' . implode(' ', $rest) : '';

        Runner::run($event, ["{$phpstan} analyse" . static::memoryLimit($event) . $extra . ' ' . $paths]);
    }

    /** Apply Rector changes. Extra args are appended. */
    public static function rectorFix(Event $event): void
    {
        $rector = Runner::requireBin($event, 'rector', 'rector/rector');
        Runner::run($event, ["{$rector} process" . Runner::args($event)]);
    }

    /** Show Rector changes without applying them (non-zero exit when changes are pending). */
    public static function rectorCheck(Event $event): void
    {
        $rector = Runner::requireBin($event, 'rector', 'rector/rector');
        Runner::run($event, ["{$rector} process --dry-run" . Runner::args($event)]);
    }

    /**
     * Check code against a PHP version range with PHPCompatibility.
     *
     * The range comes from PHP_COMPAT_VERSION (default `8.2-`). Pass paths after `--`;
     * with none, the whole project is scanned (vendor excluded).
     *
     *   composer php:compat
     *   PHP_COMPAT_VERSION=8.2-8.4 composer php:compat -- src
     */
    public static function phpCompat(Event $event): void
    {
        $phpcs = Runner::requireBin($event, 'phpcs', 'squizlabs/php_codesniffer and phpcompatibility/php-compatibility');
        $version = getenv('PHP_COMPAT_VERSION') ?: '8.2-';

        // Options that take their value as a separate argument must not be mistaken for paths.
        $valueOptions = [
            '--runtime-set' => 2, '--standard' => 1, '--extensions' => 1, '--ignore' => 1, '--report' => 1,
            '--report-file' => 1, '--sniffs' => 1, '--exclude' => 1, '--severity' => 1, '--error-severity' => 1,
            '--warning-severity' => 1, '--basepath' => 1, '--parallel' => 1, '--encoding' => 1, '--tab-width' => 1, '-d' => 1,
        ];
        $hasPath = false;
        $arguments = array_values($event->getArguments());
        for ($i = 0, $n = count($arguments); $i < $n; $i++) {
            $arg = $arguments[$i];
            if (isset($valueOptions[$arg])) {
                $i += $valueOptions[$arg];
            } elseif (!str_starts_with($arg, '-')) {
                $hasPath = true;
            }
        }

        $cmd = "{$phpcs} -p --standard=PHPCompatibility --runtime-set testVersion " . escapeshellarg($version)
            . ' --extensions=php --ignore=vendor,node_modules' . Runner::args($event) . ($hasPath ? '' : ' .');

        Runner::run($event, [$cmd]);
    }

    /**
     * @return list<string>
     */
    private static function changedPhpFiles(string $base, bool $explicitBase = true): array
    {
        $files = [];

        // In a repository without commits the default HEAD does not exist yet: compare against the
        // staged files instead. An explicitly requested base that does not exist is still an error.
        $diff = !$explicitBase && !self::gitSucceeds(['git', 'rev-parse', '--verify', '--quiet', $base . '^{commit}'])
            ? ['git', 'diff', '-z', '--cached', '--name-only', '--diff-filter=ACMR', '--', '*.php']
            : ['git', 'diff', '-z', '--name-only', '--diff-filter=ACMR', $base, '--', '*.php'];

        foreach ([
            $diff,
            ['git', 'ls-files', '-z', '--others', '--exclude-standard', '--', '*.php'],
        ] as $command) {
            foreach (explode("\0", self::git($command)) as $line) {
                if ($line !== '' && str_ends_with($line, '.php') && is_file($line)) {
                    $files[$line] = true;
                }
            }
        }

        return array_keys($files);
    }

    /**
     * @param  list<string>  $command
     */
    private static function gitSucceeds(array $command): bool
    {
        try {
            self::git($command);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Run git without a shell and return stdout; a failing git (e.g. unknown --base ref) is an error, not "no changes".
     *
     * @param  list<string>  $command
     */
    private static function git(array $command): string
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start git.');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException('git ' . $command[1] . ' failed: ' . ($stderr !== '' ? $stderr : 'unknown error'));
        }

        return $stdout;
    }

    /** Alias for analyse — consistent with 'check' naming. */
    public static function check(Event $event): void
    {
        static::analyse($event);
    }

    /** Run both Pint check and PHPStan in sequence — useful for CI. */
    public static function all(Event $event): void
    {
        static::pintCheck($event);
        static::analyse($event);
    }

    /** Run SonarQube scanner. Extra args are appended (e.g. -Dsonar.branch.name=dev). */
    public static function sonar(Event $event): void
    {
        Runner::run($event, ['sonar-scanner' . Runner::args($event)]);
    }
}
