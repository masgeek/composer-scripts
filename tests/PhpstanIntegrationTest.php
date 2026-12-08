<?php

namespace Masgeek\ComposerScripts\Tests;

use Masgeek\ComposerScripts\NamedArgs\Fixer;
use Masgeek\ComposerScripts\NamedArgs\PhpstanReport;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Runs real PHPStan with a rule that uses ParameterResolver and the namedArgs ErrorFormatter,
 * then feeds the report to the fixer. Fails if PHPStan resolves wrong names or the report format drifts.
 */
class PhpstanIntegrationTest extends BaseTestCase
{
    private function phpstan(): ?string
    {
        $candidates = array_filter([
            getenv('PHPSTAN_BIN') ?: null,
            dirname(__DIR__) . '/vendor/phpstan/phpstan/phpstan',
        ]);

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function test_real_phpstan_metadata_drives_the_fixer(): void
    {
        $phpstan = $this->phpstan();

        if ($phpstan === null) {
            $this->markTestSkipped('phpstan/phpstan is not installed (set PHPSTAN_BIN to run this test).');
        }

        $root = dirname(__DIR__);
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cs-phpstan-' . bin2hex(random_bytes(6));
        mkdir($dir);

        try {
            $sample = $dir . DIRECTORY_SEPARATOR . 'sample.php';
            copy($root . '/tests/Fixtures/Phpstan/sample.php', $sample);

            // A tiny bootstrap keeps the test independent of how this package's autoloader is set up.
            file_put_contents($dir . '/bootstrap.php', "<?php\n" . implode("\n", array_map(
                fn (string $f) => 'require_once ' . var_export($root . '/' . $f, true) . ';',
                ['src/NamedArgs/ParameterResolver.php', 'src/NamedArgs/ErrorFormatter.php', 'tests/Fixtures/Phpstan/NamedArgsRule.php'],
            )) . "\n");

            file_put_contents($dir . '/phpstan.neon', implode("\n", [
                'parameters:',
                '    level: 0',
                'services:',
                '    errorFormatter.namedArgs:',
                '        class: Masgeek\ComposerScripts\NamedArgs\ErrorFormatter',
                '    -',
                '        class: Masgeek\ComposerScripts\Tests\Fixtures\Phpstan\NamedArgsRule',
                '        tags:',
                '            - phpstan.rules.rule',
                '',
            ]));

            $process = proc_open(
                [PHP_BINARY, $phpstan, 'analyse', '-c', $dir . '/phpstan.neon', '--error-format=namedArgs', '--no-progress', '--memory-limit=1G', '--autoload-file=' . $dir . '/bootstrap.php', $sample],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $dir,
            );
            $json = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            proc_close($process);

            try {
                $targets = PhpstanReport::parse($json)[$sample] ?? [];
            } catch (\InvalidArgumentException $e) {
                $this->fail($e->getMessage() . "
stdout: {$json}
stderr: {$stderr}");
            }
            // PHPStan reports `?->` calls twice (MethodCall + NullsafeMethodCall); the fixer collapses them.
            $this->assertGreaterThanOrEqual(4, count($targets), "PHPStan output: {$json}
{$stderr}");

            $source = (string) file_get_contents($sample);
            $result = (new Fixer())->fix($source, $targets);

            $this->assertSame([], $result->skipped);
            $this->assertCount(4, $result->fixed);
            $this->assertStringContainsString("send(to: 'a@example.com', body: 'hello')", $result->source);
            $this->assertStringContainsString('make(first: 1, second: 2)', $result->source);
            $this->assertStringContainsString("hash(algo: 'sha256', data: 'data')", $result->source);
            $this->assertStringContainsString("?->send(to: 'b@example.com', body: 'again')", $result->source);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }
}
