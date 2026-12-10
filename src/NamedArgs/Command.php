<?php

namespace Masgeek\ComposerScripts\NamedArgs;

use InvalidArgumentException;
use RuntimeException;

/**
 * CLI driver for the named-arguments fixer.
 *
 * Exit codes: 0 = nothing left to do, 1 = some calls were skipped or failed lint, 2 = usage / runtime error.
 */
final class Command
{
    public const USAGE = <<<'TXT'
Usage: fix-named-args [options] [-- path ...]

Rewrites positional arguments to named arguments for PHPStan `namedArguments.required` errors.

Options:
  --project=DIR      Project root (default: current directory)
  --json=FILE|-      Read PHPStan JSON output (with metadata) from a file or stdin instead of running PHPStan
  --phpstan=BIN      PHPStan binary (default: vendor/bin/phpstan inside the project)
  --config=FILE      PHPStan configuration file, passed as -c
  --memory-limit=N   PHPStan memory limit (default: $PHPSTAN_MEMORY_LIMIT or 1G)
  --format=NAME      PHPStan error formatter that emits metadata (default: namedArgs)
  --path=PATH        Only analyse and fix files under this path (repeatable; also accepted after `--`).
                     Passed to PHPStan, so the run is faster; ignored by --json, which only filters
  --dry-run          Report what would change without writing files
  --no-lint          Skip the `php -l` check on rewritten files
  -h, --help         Show this help
TXT;

    /** @var callable(string): void */
    private $out;

    /**
     * @param  callable(string): void|null  $out
     */
    public function __construct(?callable $out = null, private readonly float $heartbeatInterval = 10.0)
    {
        $this->out = $out ?? static function (string $line): void {
            fwrite(STDOUT, $line . PHP_EOL);
        };
    }

    /**
     * @param  list<string>  $args  Arguments without the script name.
     */
    public function run(array $args): int
    {
        try {
            $options = $this->parseArgs($args);
        } catch (InvalidArgumentException $e) {
            $this->line('error: ' . $e->getMessage());
            $this->line(self::USAGE);

            return 2;
        }

        if ($options['help']) {
            $this->line(self::USAGE);

            return 0;
        }

        $project = realpath($options['project']);
        if ($project === false || !is_dir($project)) {
            $this->line('error: project directory not found: ' . $options['project']);

            return 2;
        }

        try {
            $json = $options['json'] !== null ? $this->readJson($options['json']) : $this->runPhpstan($project, $options);
            $grouped = PhpstanReport::parse($json);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->line('error: ' . $e->getMessage());

            return 2;
        }

        $filters = array_map(
            fn (string $p) => $this->normalize($this->isAbsolute($p) ? $p : $project . DIRECTORY_SEPARATOR . $p),
            $options['paths'],
        );

        $fixer = new Fixer();
        $totalFixed = 0;
        $totalSkipped = 0;
        $failures = 0;

        $queue = [];
        foreach ($grouped as $file => $targets) {
            $path = $this->isAbsolute($file) ? $file : $project . DIRECTORY_SEPARATOR . $file;

            if ($filters === [] || $this->matches($this->normalize($path), $filters)) {
                $queue[] = [$path, $targets];
            }
        }

        $total = count($queue);
        $this->line(sprintf('Fixing %d file(s) with named-argument errors...', $total));

        foreach ($queue as $index => [$path, $targets]) {
            $progress = sprintf('[%d/%d] ', $index + 1, $total);
            $display = $progress . $this->relative($project, $path);
            $source = is_file($path) ? file_get_contents($path) : false;

            if ($source === false) {
                $this->line("{$display}: cannot read file");
                $failures++;

                continue;
            }

            $result = $fixer->fix($source, $targets);

            if ($result->changed() && !$options['noLint']) {
                $error = $this->lint($result->source);
                if ($error !== null) {
                    $this->line("{$display}: rewrite failed php -l, file left untouched: {$error}");
                    $failures++;
                    $totalSkipped += count($targets);

                    continue;
                }
            }

            if ($result->changed() && !$options['dryRun'] && file_put_contents($path, $result->source) === false) {
                $this->line("{$display}: cannot write file");
                $failures++;

                continue;
            }

            $verb = $options['dryRun'] ? 'would fix' : 'fixed';
            $this->line(sprintf('%s: %s %d, skipped %d', $display, $verb, count($result->fixed), count($result->skipped)));

            foreach ($result->skipped as $skip) {
                $this->line(sprintf('  line %d: %s: %s', $skip['target']->line, $skip['target']->callee ?? 'call', $skip['reason']));
            }

            $totalFixed += count($result->fixed);
            $totalSkipped += count($result->skipped);
        }

        $this->line(sprintf(
            '%s %d call(s); %d skipped for manual review.%s',
            $options['dryRun'] ? 'Would fix' : 'Fixed',
            $totalFixed,
            $totalSkipped,
            $options['dryRun'] ? ' (dry run, no files written)' : '',
        ));

        return $totalSkipped > 0 || $failures > 0 ? 1 : 0;
    }

    /**
     * @param  list<string>  $args
     * @return array{project: string, json: string|null, phpstan: string|null, config: string|null, memory: string, format: string, paths: list<string>, dryRun: bool, noLint: bool, help: bool}
     */
    private function parseArgs(array $args): array
    {
        $o = [
            'project' => getcwd() ?: '.',
            'json' => null,
            'phpstan' => null,
            'config' => null,
            'memory' => getenv('PHPSTAN_MEMORY_LIMIT') ?: '1G',
            'format' => 'namedArgs',
            'paths' => [],
            'dryRun' => false,
            'noLint' => false,
            'help' => false,
        ];

        $rest = false;

        foreach ($args as $arg) {
            if ($rest) {
                $o['paths'][] = $arg;

                continue;
            }

            if ($arg === '--') {
                $rest = true;

                continue;
            }

            if ($arg === '--dry-run') {
                $o['dryRun'] = true;
            } elseif ($arg === '--no-lint') {
                $o['noLint'] = true;
            } elseif ($arg === '-h' || $arg === '--help') {
                $o['help'] = true;
            } elseif (preg_match('/^--(project|json|phpstan|config|memory-limit|format|path)=(.+)$/s', $arg, $m) === 1) {
                match ($m[1]) {
                    'project' => $o['project'] = $m[2],
                    'json' => $o['json'] = $m[2],
                    'phpstan' => $o['phpstan'] = $m[2],
                    'config' => $o['config'] = $m[2],
                    'memory-limit' => $o['memory'] = $m[2],
                    'format' => $o['format'] = $m[2],
                    'path' => $o['paths'][] = $m[2],
                };
            } elseif (!str_starts_with($arg, '-')) {
                $o['paths'][] = $arg;
            } else {
                throw new InvalidArgumentException("unknown option {$arg}");
            }
        }

        return $o;
    }

    private function readJson(string $source): string
    {
        $json = $source === '-' ? stream_get_contents(STDIN) : (is_file($source) ? file_get_contents($source) : false);

        if ($json === false || $json === '') {
            throw new RuntimeException("cannot read PHPStan JSON from {$source}");
        }

        return $json;
    }

    /**
     * @param  array{phpstan: string|null, config: string|null, memory: string, format: string, paths: list<string>}  $options
     */
    private function runPhpstan(string $project, array $options): string
    {
        $bin = $options['phpstan'] ?? $project . '/vendor/bin/phpstan';

        if (!is_file($bin)) {
            throw new RuntimeException("PHPStan binary not found at {$bin} (use --phpstan=)");
        }

        $cmd = [PHP_BINARY, $bin, 'analyse', '--error-format=' . $options['format'], '--no-progress', '--no-interaction', '--memory-limit=' . $options['memory']];

        if ($options['config'] !== null) {
            $cmd[] = '--configuration=' . $options['config'];
        }

        // Narrow the analysis itself, not just the fixing: PHPStan then scans only these paths.
        if ($options['paths'] !== []) {
            $cmd[] = '--'; // a path starting with '-' must not be read as an option
        }

        foreach ($options['paths'] as $path) {
            $cmd[] = $path;
        }

        $this->line($options['paths'] === [] ? 'Running PHPStan (this can take a while)...' : 'Running PHPStan on ' . implode(', ', $options['paths']) . '...');

        [$stdout, $stderr] = $this->exec($cmd, $project, fn (int $seconds) => $this->line("  PHPStan still running... {$seconds}s elapsed"));

        if (!str_contains($stdout, '{')) {
            throw new RuntimeException(
                "PHPStan produced no JSON. Is the '{$options['format']}' error formatter registered in phpstan.neon?\n" . trim($stderr . "\n" . $stdout)
            );
        }

        return $stdout;
    }

    private function lint(string $source): ?string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'fna');

        if ($tmp === false) {
            return 'cannot create temp file';
        }

        try {
            file_put_contents($tmp, $source);
            [$stdout, $stderr, $code] = $this->exec([PHP_BINARY, '-d', 'display_errors=0', '-l', $tmp], null);

            return $code === 0 ? null : trim($stdout . $stderr);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * @param  list<string>  $cmd
     * @return array{0: string, 1: string, 2: int}
     */
    private function exec(array $cmd, ?string $cwd, ?callable $heartbeat = null): array
    {
        // Output goes to temp files, not pipes: unlike pipes, files cannot fill up and block the child, and polling
        // the process status keeps working on Windows, where reading a quiet non-blocking pipe blocks.
        $outFile = tempnam(sys_get_temp_dir(), 'fno');
        $errFile = tempnam(sys_get_temp_dir(), 'fne');

        if ($outFile === false || $errFile === false) {
            throw new RuntimeException('cannot create temp file');
        }

        try {
            $process = proc_open($cmd, [1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']], $pipes, $cwd);

            if (!is_resource($process)) {
                throw new RuntimeException('cannot start ' . $cmd[0]);
            }

            if ($heartbeat === null) {
                // Nothing to report while waiting, so block instead of polling (keeps short runs like `php -l` fast).
                $exitCode = proc_close($process);

                return [(string) file_get_contents($outFile), (string) file_get_contents($errFile), $exitCode];
            }

            $started = microtime(true);
            $beat = 0;
            $exitCode = -1;

            while (true) {
                $status = proc_get_status($process);

                if (!$status['running']) {
                    $exitCode = $status['exitcode'];

                    break;
                }

                usleep(50000);

                // One line per interval (10s by default): visible in CI logs and when piped, unlike a spinner.
                $elapsed = microtime(true) - $started;
                if ($elapsed >= ($beat + 1) * $this->heartbeatInterval) {
                    $beat = (int) floor($elapsed / $this->heartbeatInterval);
                    $heartbeat((int) $elapsed);
                }
            }

            proc_close($process);

            return [(string) file_get_contents($outFile), (string) file_get_contents($errFile), $exitCode];
        } finally {
            @unlink($outFile);
            @unlink($errFile);
        }
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    private function normalize(string $path): string
    {
        $real = realpath($path);

        return rtrim(str_replace('\\', '/', $real !== false ? $real : $path), '/');
    }

    /**
     * @param  list<string>  $filters
     */
    private function matches(string $path, array $filters): bool
    {
        foreach ($filters as $filter) {
            if ($path === $filter || str_starts_with($path, $filter . '/')) {
                return true;
            }
        }

        return false;
    }

    private function relative(string $project, string $path): string
    {
        $project = $this->normalize($project);
        $path = $this->normalize($path);

        return str_starts_with($path, $project . '/') ? substr($path, strlen($project) + 1) : $path;
    }

    private function line(string $text): void
    {
        ($this->out)($text);
    }
}
