<?php

namespace Masgeek\ComposerScripts\Tests;

use Masgeek\ComposerScripts\CodeQuality;
use Masgeek\ComposerScripts\Hooks;
use RuntimeException;

class ExtraScriptsTest extends TestCase
{
    private function bin(string $name, string $log): string
    {
        $project = $this->createTempDir();
        $this->createLoggingBatch($project . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $this->scriptName($name), $log);

        return $project;
    }

    public function test_baseline_rector_and_compat_invocations(): void
    {
        $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'extra-' . bin2hex(random_bytes(6)) . '.log';
        $project = $this->bin('phpstan', $log);
        $this->createLoggingBatch($project . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $this->scriptName('rector'), $log);
        $this->createLoggingBatch($project . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $this->scriptName('phpcs'), $log);
        $vendor = $project . DIRECTORY_SEPARATOR . 'vendor';

        try {
            CodeQuality::baseline($this->createEvent($vendor, [], $this->createIoCollector()));
            CodeQuality::rectorFix($this->createEvent($vendor, ['src'], $this->createIoCollector()));
            CodeQuality::rectorCheck($this->createEvent($vendor, [], $this->createIoCollector()));
            CodeQuality::phpCompat($this->createEvent($vendor, ['src'], $this->createIoCollector()));
            CodeQuality::phpCompat($this->createEvent($vendor, [], $this->createIoCollector()));

            $lines = $this->readLogLines($log);
        } finally {
            @unlink($log);
        }

        $this->assertSame('analyse --generate-baseline --memory-limit=256M', $lines[0]);
        $this->assertSame('process src', $lines[1]);
        $this->assertSame('process --dry-run', $lines[2]);
        $this->assertStringStartsWith('-p --standard=PHPCompatibility --runtime-set testVersion', $lines[3]);
        $this->assertStringEndsWith(' src', $lines[3]);
        $this->assertStringEndsWith(' .', $lines[4]);
    }

    public function test_phpstan_diff_analyses_only_changed_php_files(): void
    {
        $repo = $this->createTempDir();
        $log = $repo . DIRECTORY_SEPARATOR . 'phpstan.log';
        $this->createLoggingBatch($repo . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $this->scriptName('phpstan'), $log);

        $this->writeFile($repo . DIRECTORY_SEPARATOR . 'a.php', "<?php\n");
        $this->writeFile($repo . DIRECTORY_SEPARATOR . 'b.php', "<?php\n");
        chdir($repo);
        shell_exec('git init -q && git add a.php b.php && git -c user.name=t -c user.email=t@t commit -q -m init 2>&1');
        $this->writeFile($repo . DIRECTORY_SEPARATOR . 'a.php', "<?php\n// changed\n");
        $this->writeFile($repo . DIRECTORY_SEPARATOR . 'c.php', "<?php\n");

        CodeQuality::diff($this->createEvent($repo . DIRECTORY_SEPARATOR . 'vendor', ['--base=HEAD', '--level=8'], $this->createIoCollector()));

        $line = $this->readLogLines($log)[0];
        $this->assertStringStartsWith('analyse --memory-limit=256M --level=8 ', $line);
        $this->assertStringContainsString('a.php', $line);
        $this->assertStringContainsString('c.php', $line);
        $this->assertStringNotContainsString('b.php', $line);
    }

    public function test_phpstan_diff_does_nothing_when_no_php_changes(): void
    {
        $repo = $this->createTempDir();
        $log = $repo . DIRECTORY_SEPARATOR . 'phpstan.log';
        $this->createLoggingBatch($repo . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $this->scriptName('phpstan'), $log);
        $this->writeFile($repo . DIRECTORY_SEPARATOR . 'a.php', "<?php\n");
        chdir($repo);
        shell_exec('git init -q && git add a.php && git -c user.name=t -c user.email=t@t commit -q -m init 2>&1');

        $writes = [];
        CodeQuality::diff($this->createEvent($repo . DIRECTORY_SEPARATOR . 'vendor', [], $this->createIoCollector($writes)));

        $this->assertFileDoesNotExist($log);
        $this->assertStringContainsString('No changed PHP files', implode("\n", array_map('strval', $writes)));
    }

    public function test_hooks_install_writes_hook_and_protects_foreign_hooks(): void
    {
        $repo = $this->createTempDir();
        chdir($repo);
        shell_exec('git init -q 2>&1');

        $event = $this->createEvent($repo . DIRECTORY_SEPARATOR . 'vendor', [], $this->createIoCollector());
        Hooks::install($event);

        $hook = $repo . DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR . 'hooks' . DIRECTORY_SEPARATOR . 'pre-commit';
        $this->assertFileExists($hook);
        $this->assertStringContainsString('composer phpstan:diff', (string) file_get_contents($hook));

        Hooks::install($event);

        file_put_contents($hook, "#!/bin/sh\necho custom\n");
        $this->expectException(RuntimeException::class);
        Hooks::install($event);
    }

    public function test_phpstan_diff_fails_loudly_when_git_cannot_diff_the_base(): void
    {
        $repo = $this->createTempDir();
        $log = $repo . DIRECTORY_SEPARATOR . 'phpstan.log';
        $this->createLoggingBatch($repo . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $this->scriptName('phpstan'), $log);
        $this->writeFile($repo . DIRECTORY_SEPARATOR . 'a.php', "<?php\n");
        chdir($repo);
        shell_exec('git init -q && git add a.php && git -c user.name=t -c user.email=t@t commit -q -m init 2>&1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('git diff failed');

        CodeQuality::diff($this->createEvent($repo . DIRECTORY_SEPARATOR . 'vendor', ['--base=origin/does-not-exist'], $this->createIoCollector()));
    }

    public function test_phpstan_diff_works_in_a_repository_without_commits(): void
    {
        $repo = $this->createTempDir();
        $log = $repo . DIRECTORY_SEPARATOR . 'phpstan.log';
        $this->createLoggingBatch($repo . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $this->scriptName('phpstan'), $log);
        $this->writeFile($repo . DIRECTORY_SEPARATOR . 'staged.php', "<?php\n");
        $this->writeFile($repo . DIRECTORY_SEPARATOR . 'loose.php', "<?php\n");
        chdir($repo);
        shell_exec('git init -q && git add staged.php 2>&1');

        CodeQuality::diff($this->createEvent($repo . DIRECTORY_SEPARATOR . 'vendor', [], $this->createIoCollector()));

        $line = $this->readLogLines($log)[0];
        $this->assertStringContainsString('staged.php', $line);
        $this->assertStringContainsString('loose.php', $line);
    }

    public function test_php_compat_keeps_the_default_path_when_options_take_separate_values(): void
    {
        $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'compat-' . bin2hex(random_bytes(6)) . '.log';
        $project = $this->bin('phpcs', $log);
        $vendor = $project . DIRECTORY_SEPARATOR . 'vendor';

        try {
            CodeQuality::phpCompat($this->createEvent($vendor, ['--runtime-set', 'ignore_warnings_on_exit', '1'], $this->createIoCollector()));
            CodeQuality::phpCompat($this->createEvent($vendor, ['--runtime-set', 'ignore_warnings_on_exit', '1', 'src'], $this->createIoCollector()));
            $lines = $this->readLogLines($log);
        } finally {
            @unlink($log);
        }

        $this->assertStringEndsWith(' .', $lines[0]);
        $this->assertStringEndsWith(' src', $lines[1]);
        $this->assertStringNotContainsString(' .', substr($lines[1], -6));
    }

    public function test_hooks_install_reports_a_hook_it_cannot_write(): void
    {
        $repo = $this->createTempDir();
        chdir($repo);
        shell_exec('git init -q 2>&1');
        mkdir($repo . DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR . 'hooks' . DIRECTORY_SEPARATOR . 'pre-commit', 0777, true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot write the pre-commit hook');

        Hooks::install($this->createEvent($repo . DIRECTORY_SEPARATOR . 'vendor', ['--force'], $this->createIoCollector()));
    }

    public function test_hooks_install_outside_a_git_repository_fails(): void
    {
        $dir = $this->createTempDir();
        chdir($dir);

        $this->expectException(RuntimeException::class);
        Hooks::install($this->createEvent($dir . DIRECTORY_SEPARATOR . 'vendor', [], $this->createIoCollector()));
    }

    public function test_sonar_runs_scanner_with_extra_args(): void
    {
        $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sonar-' . bin2hex(random_bytes(6)) . '.log';
        $dir = $this->createTempDir();
        $this->createLoggingBatch($dir . DIRECTORY_SEPARATOR . $this->scriptName('sonar-scanner'), $log);
        $this->prependPath($dir);

        try {
            CodeQuality::sonar($this->createEvent($dir . DIRECTORY_SEPARATOR . 'vendor', ['-Dsonar.branch.name=dev'], $this->createIoCollector()));
            $lines = $this->readLogLines($log);
        } finally {
            @unlink($log);
        }

        $this->assertSame(['-Dsonar.branch.name=dev'], $lines);
    }
}
