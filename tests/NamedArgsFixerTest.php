<?php

namespace Masgeek\ComposerScripts\Tests;

use Masgeek\ComposerScripts\CodeQuality;
use Masgeek\ComposerScripts\NamedArgs\Command;
use Masgeek\ComposerScripts\NamedArgs\Fixer;
use Masgeek\ComposerScripts\NamedArgs\PhpstanReport;
use Masgeek\ComposerScripts\NamedArgs\Target;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;

class NamedArgsFixerTest extends TestCase
{
    /**
     * Build a target for the call whose source text is exactly $snippet.
     *
     * @param  list<string>|null  $params
     */
    private function target(string $source, string $snippet, string $nodeClass, ?array $params, ?string $reason = null, int $occurrence = 0, ?string $callee = null): Target
    {
        $callee ??= preg_match('/([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $snippet, $m) === 1 ? $m[1] . '()' : 'x()';
        $offset = -1;
        for ($i = 0; $i <= $occurrence; $i++) {
            $offset = strpos($source, $snippet, $offset + 1);
            $this->assertNotFalse($offset, "snippet not found: {$snippet}");
        }

        return new Target(
            file: 'x.php',
            line: substr_count(substr($source, 0, $offset), "\n") + 1,
            message: 'Call to x() passes 2 positional arguments.',
            params: $params,
            reason: $reason,
            start: $offset,
            end: $offset + strlen($snippet) - 1,
            nodeClass: $nodeClass,
            callee: $callee,
        );
    }

    public function test_static_facade_call_is_rewritten(): void
    {
        $src = "<?php\nLog::error('boom, (really)', ['a' => 1]);\n";
        $t = $this->target($src, "Log::error('boom, (really)', ['a' => 1])", StaticCall::class, ['message', 'context']);

        $result = (new Fixer())->fix($src, [$t]);

        $this->assertSame("<?php\nLog::error(message: 'boom, (really)', context: ['a' => 1]);\n", $result->source);
        $this->assertCount(1, $result->fixed);
    }

    public function test_method_nullsafe_and_function_calls(): void
    {
        $src = "<?php\n\$r = \$x->input('a', 1);\n\$s = \$y?->input('b', 2);\n\$h = hash('sha256', \$d);\n";

        $result = (new Fixer())->fix($src, [
            $this->target($src, "\$x->input('a', 1)", MethodCall::class, ['key', 'default']),
            $this->target($src, "\$y?->input('b', 2)", NullsafeMethodCall::class, ['key', 'default']),
            $this->target($src, "hash('sha256', \$d)", FuncCall::class, ['algo', 'data']),
        ]);

        $this->assertSame(
            "<?php\n\$r = \$x->input(key: 'a', default: 1);\n\$s = \$y?->input(key: 'b', default: 2);\n\$h = hash(algo: 'sha256', data: \$d);\n",
            $result->source,
        );
        $this->assertCount(3, $result->fixed);
    }

    public function test_nullsafe_call_reported_twice_by_phpstan_is_fixed_once(): void
    {
        $src = "<?php\n\$s = \$y?->input('b', 2);\n";
        $snippet = "\$y?->input('b', 2)";

        $result = (new Fixer())->fix($src, [
            $this->target($src, $snippet, MethodCall::class, ['key', 'default']),
            $this->target($src, $snippet, NullsafeMethodCall::class, ['key', 'default']),
        ]);

        $this->assertSame("<?php\n\$s = \$y?->input(key: 'b', default: 2);\n", $result->source);
        $this->assertCount(1, $result->fixed);
        $this->assertSame([], $result->skipped);
    }

    public function test_multiline_and_nested_calls_keep_formatting(): void
    {
        $src = <<<'PHP'
<?php
Cache::put(
    'key',
    Arr::get($data, 'a.b'),   // trailing comment
    300
);
PHP;
        $outer = "Cache::put(\n    'key',\n    Arr::get(\$data, 'a.b'),   // trailing comment\n    300\n)";

        $result = (new Fixer())->fix($src, [
            $this->target($src, $outer, StaticCall::class, ['key', 'value', 'ttl']),
            $this->target($src, "Arr::get(\$data, 'a.b')", StaticCall::class, ['array', 'key']),
        ]);

        $expected = <<<'PHP'
<?php
Cache::put(
    key: 'key',
    value: Arr::get(array: $data, key: 'a.b'),   // trailing comment
    ttl: 300
);
PHP;

        $this->assertSame($expected, $result->source);
    }

    public function test_chained_calls_sharing_a_start_offset_are_distinguished(): void
    {
        $src = "<?php\n\$a->first(1, 2)->second(3, 4);\n";

        $result = (new Fixer())->fix($src, [
            $this->target($src, "\$a->first(1, 2)->second(3, 4)", MethodCall::class, ['c', 'd'], null, 0, 'second()'),
        ]);

        $this->assertSame("<?php\n\$a->first(1, 2)->second(c: 3, d: 4);\n", $result->source);
    }

    public function test_crlf_line_endings_are_preserved(): void
    {
        $src = "<?php\r\n\$x = foo(\r\n    1,\r\n    2\r\n);\r\n";
        $snippet = "foo(\r\n    1,\r\n    2\r\n)";

        $result = (new Fixer())->fix($src, [$this->target($src, $snippet, FuncCall::class, ['a', 'b'])]);

        $this->assertSame("<?php\r\n\$x = foo(\r\n    a: 1,\r\n    b: 2\r\n);\r\n", $result->source);
    }

    public function test_spread_and_unresolved_calls_are_reported_not_guessed(): void
    {
        $src = "<?php\nf(...\$a, 1);\n\$o->update(1, 2);\n\$o->other(1, 2);\n";

        $result = (new Fixer())->fix($src, [
            $this->target($src, 'f(...$a, 1)', FuncCall::class, ['a', 'b']),
            $this->target($src, '$o->update(1, 2)', MethodCall::class, null, 'ambiguous callee: A::update(x) vs B::update(y)'),
            $this->target($src, '$o->other(1, 2)', MethodCall::class, null),
        ]);

        $this->assertSame($src, $result->source);
        $this->assertSame([], $result->fixed);
        $this->assertCount(3, $result->skipped);
        $this->assertSame('call uses argument unpacking', $result->skipped[0]['reason']);
        $this->assertStringContainsString('ambiguous callee', $result->skipped[1]['reason']);
        $this->assertStringContainsString('no parameter metadata', $result->skipped[2]['reason']);
    }

    public function test_already_named_call_is_skipped(): void
    {
        $src = "<?php\nfoo(a: 1, b: 2);\n";

        $result = (new Fixer())->fix($src, [$this->target($src, 'foo(a: 1, b: 2)', FuncCall::class, ['a', 'b'])]);

        $this->assertSame($src, $result->source);
        $this->assertSame('no positional arguments', $result->skipped[0]['reason']);
    }

    public function test_mixed_call_only_names_positional_arguments(): void
    {
        $src = "<?php\nfoo(1, 2, c: 3);\n";

        $result = (new Fixer())->fix($src, [$this->target($src, 'foo(1, 2, c: 3)', FuncCall::class, ['a', 'b', 'c'])]);

        $this->assertSame("<?php\nfoo(a: 1, b: 2, c: 3);\n", $result->source);
    }

    public function test_stale_position_is_reported(): void
    {
        $src = "<?php\nfoo(1, 2);\n";
        $target = new Target('x.php', 2, 'Call to foo() passes 2 positional arguments.', ['a', 'b'], null, 100, 110, FuncCall::class, 'foo()');

        $result = (new Fixer())->fix($src, [$target]);

        $this->assertSame($src, $result->source);
        $this->assertStringContainsString('call not found', $result->skipped[0]['reason']);
    }

    public function test_internal_function_fallback_without_metadata(): void
    {
        $src = "<?php\n\$h = hash('sha256', \$d);\n\$x = \$o->update(1, 2);\n";
        $report = new Target('x.php', 2, 'Call to hash() passes 2 positional arguments. Use', null, null, null, null, null, 'hash()');
        $method = new Target('x.php', 3, 'Call to ->update() passes 2 positional arguments. Use', null, null, null, null, null, '->update()');

        $result = (new Fixer())->fix($src, [$report, $method]);

        $this->assertSame("<?php\n\$h = hash(algo: 'sha256', data: \$d);\n\$x = \$o->update(1, 2);\n", $result->source);
        $this->assertCount(1, $result->skipped);
    }

    public function test_report_parser_extracts_only_named_argument_errors(): void
    {
        $json = json_encode(['totals' => [], 'files' => [
            '/p/a.php' => ['messages' => [
                ['message' => 'Call to Log::error() passes 2 positional arguments. Use', 'line' => 4, 'identifier' => 'namedArguments.required',
                    'metadata' => ['params' => ['message', 'context'], 'start' => 10, 'end' => 20, 'nodeClass' => StaticCall::class]],
                ['message' => 'Other', 'line' => 5, 'identifier' => 'other.id'],
            ]],
        ]]);

        $grouped = PhpstanReport::parse("Note: using config\n" . $json);

        $this->assertCount(1, $grouped['/p/a.php']);
        $this->assertSame(['message', 'context'], $grouped['/p/a.php'][0]->params);
        $this->assertSame('Log::error()', $grouped['/p/a.php'][0]->callee);
    }

    public function test_command_dry_run_then_write_with_path_filter(): void
    {
        $dir = $this->createTempDir();
        mkdir($dir . '/app');
        mkdir($dir . '/other');
        $a = "<?php\r\n\$h = hash('sha256', \$d);\r\n";
        file_put_contents($dir . '/app/a.php', $a);
        file_put_contents($dir . '/other/b.php', $a);

        $meta = fn (string $file) => ['message' => 'Call to hash() passes 2 positional arguments.', 'line' => 2, 'identifier' => 'namedArguments.required',
            'metadata' => ['params' => ['algo', 'data'], 'start' => strpos($a, 'hash'), 'end' => strpos($a, ');') , 'nodeClass' => FuncCall::class, 'callee' => 'hash()']];
        file_put_contents($dir . '/report.json', json_encode(['files' => [
            $dir . '/app/a.php' => ['messages' => [$meta('a')]],
            $dir . '/other/b.php' => ['messages' => [$meta('b')]],
        ]]));

        $lines = [];
        $cmd = new Command(function (string $l) use (&$lines): void {
            $lines[] = $l;
        });

        $this->assertSame(0, $cmd->run(["--project={$dir}", "--json={$dir}/report.json", '--dry-run']));
        $this->assertSame($a, file_get_contents($dir . '/app/a.php'));
        $this->assertStringContainsString('dry run', end($lines));

        $this->assertSame(0, $cmd->run(["--project={$dir}", "--json={$dir}/report.json", '--path=app']));
        $this->assertSame("<?php\r\n\$h = hash(algo: 'sha256', data: \$d);\r\n", file_get_contents($dir . '/app/a.php'));
        $this->assertSame($a, file_get_contents($dir . '/other/b.php'));
    }

    public function test_analyse_fix_passes_fix_flag_and_extra_arguments(): void
    {
        $project = $this->createTempDir();
        $vendorBin = $project . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin';
        $log = $project . DIRECTORY_SEPARATOR . 'phpstan.log';
        $this->createLoggingBatch($vendorBin . DIRECTORY_SEPARATOR . $this->scriptName('phpstan'), $log);

        $event = $this->createEvent($project . DIRECTORY_SEPARATOR . 'vendor', ['app/Http'], $this->createIoCollector());

        CodeQuality::analyseFix($event);

        $this->assertSame(['analyse --fix --memory-limit=256M app/Http'], $this->readLogLines($log));
    }

    public function test_analyse_memory_limit_is_configurable(): void
    {
        $project = $this->createTempDir();
        $vendorBin = $project . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin';
        $log = $project . DIRECTORY_SEPARATOR . 'phpstan.log';
        $this->createLoggingBatch($vendorBin . DIRECTORY_SEPARATOR . $this->scriptName('phpstan'), $log);
        $vendor = $project . DIRECTORY_SEPARATOR . 'vendor';

        $previous = getenv('PHPSTAN_MEMORY_LIMIT');

        try {
            putenv('PHPSTAN_MEMORY_LIMIT=2G');
            CodeQuality::analyse($this->createEvent($vendor, [], $this->createIoCollector()));
            CodeQuality::analyse($this->createEvent($vendor, ['--memory-limit=512M'], $this->createIoCollector()));
        } finally {
            $previous === false ? putenv('PHPSTAN_MEMORY_LIMIT') : putenv("PHPSTAN_MEMORY_LIMIT={$previous}");
        }

        $this->assertSame(['analyse --memory-limit=2G', 'analyse --memory-limit=512M'], $this->readLogLines($log));
    }

    public function test_command_exits_non_zero_when_calls_are_skipped(): void
    {
        $dir = $this->createTempDir();
        file_put_contents($dir . '/a.php', "<?php\n\$o->go(1, 2);\n");
        file_put_contents($dir . '/r.json', json_encode(['files' => [$dir . '/a.php' => ['messages' => [[
            'message' => 'Call to ->go() passes 2 positional arguments.', 'line' => 2, 'identifier' => 'namedArguments.required',
            'metadata' => ['params' => null, 'reason' => 'callee class could not be determined'],
        ]]]]]));

        $out = [];
        $code = (new Command(function (string $l) use (&$out): void {
            $out[] = $l;
        }))->run(["--project={$dir}", "--json={$dir}/r.json"]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('callee class could not be determined', implode("\n", $out));
    }
}
