<?php

namespace Masgeek\ComposerScripts\Tests;

use Masgeek\ComposerScripts\NamedArgs;
use Masgeek\ComposerScripts\NamedArgs\Command;
use Masgeek\ComposerScripts\NamedArgs\Fixer;
use Masgeek\ComposerScripts\NamedArgs\PhpstanReport;
use Masgeek\ComposerScripts\NamedArgs\Target;
use InvalidArgumentException;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use RuntimeException;

class NamedArgsEdgeCasesTest extends TestCase
{
    /**
     * @param  list<string>  $out
     */
    private function command(array &$out): Command
    {
        return new Command(function (string $line) use (&$out): void {
            $out[] = $line;
        });
    }

    private function target(string $source, string $snippet, ?array $params, ?string $reason = null): Target
    {
        $offset = strpos($source, $snippet);

        return new Target('x.php', 2, 'Call to f() passes 2 positional arguments.', $params, $reason, $offset, $offset + strlen($snippet) - 1, FuncCall::class, 'f()');
    }

    // Command -----------------------------------------------------------------

    public function test_help_and_usage_errors(): void
    {
        $out = [];
        $this->assertSame(0, $this->command($out)->run(['--help']));
        $this->assertStringContainsString('Usage: fix-named-args', implode("\n", $out));

        $out = [];
        $this->assertSame(2, $this->command($out)->run(['--bogus']));
        $this->assertStringContainsString('unknown option --bogus', $out[0]);

        $out = [];
        $this->assertSame(2, $this->command($out)->run(['--project=' . $this->createTempDir() . '/missing']));
        $this->assertStringContainsString('project directory not found', $out[0]);
    }

    public function test_unreadable_or_invalid_report_is_a_runtime_error(): void
    {
        $dir = $this->createTempDir();
        file_put_contents($dir . '/bad.json', 'not json');

        $out = [];
        $this->assertSame(2, $this->command($out)->run(["--project={$dir}", "--json={$dir}/missing.json"]));
        $this->assertStringContainsString('cannot read PHPStan JSON', $out[0]);

        $out = [];
        $this->assertSame(2, $this->command($out)->run(["--project={$dir}", "--json={$dir}/bad.json"]));
        $this->assertStringContainsString('not PHPStan JSON', $out[0]);
    }

    public function test_it_runs_phpstan_and_reads_its_json(): void
    {
        $dir = $this->createTempDir();
        $file = $dir . '/a.php';
        $source = "<?php\n\$h = hash('sha256', \$d);\n";
        file_put_contents($file, $source);

        $start = strpos($source, 'hash');
        $report = json_encode(['files' => [$file => ['messages' => [[
            'message' => 'Call to hash() passes 2 positional arguments.',
            'line' => 2,
            'identifier' => 'namedArguments.required',
            'metadata' => ['params' => ['algo', 'data'], 'start' => $start, 'end' => strpos($source, ');'), 'nodeClass' => FuncCall::class, 'callee' => 'hash()'],
        ]]]]]);

        // A stand-in "phpstan" that prints the report, preceded by the note PHPStan prints.
        file_put_contents($dir . '/fake-phpstan.php', "<?php\nfwrite(STDERR, 'err');\necho 'Note: config', PHP_EOL, " . var_export($report, true) . ";\n");

        $out = [];
        $code = $this->command($out)->run(["--project={$dir}", "--phpstan={$dir}/fake-phpstan.php", '--config=phpstan.neon', '--memory-limit=2G']);

        $this->assertSame(0, $code);
        $this->assertSame("<?php\n\$h = hash(algo: 'sha256', data: \$d);\n", file_get_contents($file));
    }

    public function test_paths_are_passed_to_phpstan_to_narrow_the_analysis(): void
    {
        $dir = $this->createTempDir();
        file_put_contents($dir . '/fake-phpstan.php', "<?php
file_put_contents(__DIR__ . '/argv.txt', implode(' ', \$argv));
echo '{\"files\":{}}';
");

        $out = [];
        $this->command($out)->run(["--project={$dir}", "--phpstan={$dir}/fake-phpstan.php", '--path=app/Http', '--', 'src']);

        $argv = file_get_contents($dir . '/argv.txt');
        $this->assertStringEndsWith('-- app/Http src', $argv);
    }

    public function test_a_quiet_phpstan_run_emits_heartbeats_and_its_json_is_still_read(): void
    {
        $dir = $this->createTempDir();
        $file = $dir . '/a.php';
        $source = "<?php
\$h = hash('sha256', \$d);
";
        file_put_contents($file, $source);

        $report = json_encode(['files' => [$file => ['messages' => [[
            'message' => 'Call to hash() passes 2 positional arguments.',
            'line' => 2,
            'identifier' => 'namedArguments.required',
            'metadata' => ['params' => ['algo', 'data'], 'start' => strpos($source, 'hash'), 'end' => strpos($source, ');'), 'nodeClass' => FuncCall::class, 'callee' => 'hash()'],
        ]]]]]);

        // Silent for 0.8s, then prints the report: several 0.2s heartbeat intervals pass first.
        file_put_contents($dir . '/slow-phpstan.php', "<?php
usleep(800000);
echo " . var_export($report, true) . ";
");

        $out = [];
        $command = new Command(function (string $line) use (&$out): void {
            $out[] = $line;
        }, 0.2);
        $code = $command->run(["--project={$dir}", "--phpstan={$dir}/slow-phpstan.php"]);

        $heartbeats = array_values(array_filter($out, static fn (string $l): bool => str_contains($l, 'PHPStan still running')));
        $this->assertGreaterThanOrEqual(2, count($heartbeats));
        $this->assertLessThan(array_search('Fixing 1 file(s) with named-argument errors...', $out, true), array_search($heartbeats[0], $out, true));
        $this->assertSame(0, $code);
        $this->assertSame("<?php
\$h = hash(algo: 'sha256', data: \$d);
", file_get_contents($file));
    }

    public function test_phpstan_without_json_or_binary_is_reported(): void
    {
        $dir = $this->createTempDir();

        $out = [];
        $this->assertSame(2, $this->command($out)->run(["--project={$dir}"]));
        $this->assertStringContainsString('PHPStan binary not found', $out[0]);

        file_put_contents($dir . '/silent.php', "<?php\necho 'no json here';\n");
        $out = [];
        $this->assertSame(2, $this->command($out)->run(["--project={$dir}", "--phpstan={$dir}/silent.php"]));
        $this->assertStringContainsString("'namedArgs' error formatter", implode("\n", $out));
    }

    public function test_relative_paths_missing_files_and_filters(): void
    {
        $dir = $this->createTempDir();
        mkdir($dir . '/src');
        file_put_contents($dir . '/src/a.php', "<?php\nf(1, 2);\n");

        $entry = fn () => ['messages' => [[
            'message' => 'Call to f() passes 2 positional arguments.', 'line' => 2, 'identifier' => 'namedArguments.required',
            'metadata' => ['params' => ['a', 'b'], 'start' => 6, 'end' => 12, 'nodeClass' => FuncCall::class, 'callee' => 'f()'],
        ]]];
        file_put_contents($dir . '/r.json', json_encode(['files' => ['src/a.php' => $entry(), 'src/gone.php' => $entry()]]));

        $out = [];
        $code = $this->command($out)->run(["--project={$dir}", "--json={$dir}/r.json", '--no-lint', '--', 'src']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('src/gone.php: cannot read file', implode("\n", $out));
        $this->assertSame("<?php\nf(a: 1, b: 2);\n", file_get_contents($dir . '/src/a.php'));
    }

    public function test_a_rewrite_that_fails_lint_leaves_the_file_untouched(): void
    {
        $dir = $this->createTempDir();
        // Parses fine (so the Fixer rewrites it) but `php -l` rejects the duplicate declaration.
        $source = "<?php\nfunction dup() {}\nfunction dup() {}\n\$x = f(1, 2);\n";
        file_put_contents($dir . '/b.php', $source);
        $start = strpos($source, 'f(1');
        file_put_contents($dir . '/r.json', json_encode(['files' => [$dir . '/b.php' => ['messages' => [[
            'message' => 'Call to f() passes 2 positional arguments.', 'line' => 4, 'identifier' => 'namedArguments.required',
            'metadata' => ['params' => ['a', 'b'], 'start' => $start, 'end' => $start + 6, 'nodeClass' => FuncCall::class, 'callee' => 'f()'],
        ]]]]]));

        $out = [];
        $this->assertSame(1, $this->command($out)->run(["--project={$dir}", "--json={$dir}/r.json"]));
        $this->assertSame($source, file_get_contents($dir . '/b.php'));
        $this->assertStringContainsString('rewrite failed php -l', implode("\n", $out));
    }

    // Fixer -------------------------------------------------------------------

    public function test_unparsable_source_is_skipped(): void
    {
        $result = (new Fixer())->fix("<?php\nfoo(1, 2;\n", [new Target('x.php', 2, 'm', ['a', 'b'])]);

        $this->assertFalse($result->changed());
        $this->assertStringContainsString('does not parse', $result->skipped[0]['reason']);
    }

    public function test_unusable_names_and_count_mismatches_are_skipped(): void
    {
        $src = "<?php\nf(1, 2);\nf(1, 2, 3);\nf(1, 2);\n";

        $first = strpos($src, 'f(1, 2)');
        $second = strpos($src, 'f(1, 2, 3)');
        $third = strrpos($src, 'f(1, 2)');

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 2, 'm', ['a', 'b'], null, $first, $first + 6, FuncCall::class, 'f()'),
            new Target('x.php', 3, 'm', ['a', 'b'], null, $second, $second + 9, FuncCall::class, 'f()'),
            new Target('x.php', 4, 'm', ['a b', 'c'], null, $third, $third + 6, FuncCall::class, 'f()'),
        ]);

        $reasons = array_column($result->skipped, 'reason');
        $this->assertCount(2, $reasons);
        $this->assertStringContainsString('resolved 2 parameter names for 3 arguments', $reasons[0]);
        $this->assertStringContainsString("unusable parameter name 'a b'", $reasons[1]);
        $this->assertCount(1, $result->fixed);
    }

    public function test_first_class_callable_and_name_clashes_are_skipped(): void
    {
        $src = "<?php\n\$f = strlen(...);\ng(1, 2, a: 3);\n";
        $callable = strpos($src, 'strlen(...)');
        $clash = strpos($src, 'g(1, 2, a: 3)');

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 2, 'm', ['string'], null, $callable, $callable + 10, FuncCall::class, 'strlen()'),
            new Target('x.php', 3, 'm', ['a', 'b', 'c'], null, $clash, $clash + 12, FuncCall::class, 'g()'),
        ]);

        $this->assertSame('first-class callable syntax', $result->skipped[0]['reason']);
        $this->assertStringContainsString("unusable parameter name 'a'", $result->skipped[1]['reason']);
    }

    public function test_fallback_reports_variadic_unknown_and_user_functions(): void
    {
        $src = "<?php\nsprintf('%s', 1);\nmystery(1, 2);\n";

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 2, 'Call to sprintf() passes 2 positional arguments.', null, null, null, null, null, 'sprintf()'),
            new Target('x.php', 3, 'Call to mystery() passes 2 positional arguments.', null, null, null, null, null, 'mystery()'),
            new Target('x.php', 9, 'Call to nothing() passes 2 positional arguments.', null, null, null, null, null, 'nothing()'),
        ]);

        $reasons = array_column($result->skipped, 'reason');
        $this->assertSame('callee has a variadic parameter', $reasons[0]);
        $this->assertSame('callee could not be resolved', $reasons[1]);
        $this->assertSame('no matching call on line 9', $reasons[2]);
    }

    public function test_ambiguous_calls_on_one_line_are_reported(): void
    {
        $src = "<?php\nhash('a', 'b'); hash('c', 'd');\n";

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 2, 'Call to hash() passes 2 positional arguments.', null, null, null, null, null, 'hash()'),
        ]);

        $this->assertStringContainsString('ambiguous: 2 matching calls', $result->skipped[0]['reason']);
    }

    public function test_metadata_reason_is_reported_verbatim(): void
    {
        $src = "<?php\nf(1, 2);\n";

        $result = (new Fixer())->fix($src, [$this->target($src, 'f(1, 2)', null, 'callee class could not be determined')]);

        $this->assertSame('callee class could not be determined', $result->skipped[0]['reason']);
    }

    public function test_option_parsing_accepts_paths_format_and_rejects_bad_values(): void
    {
        $dir = $this->createTempDir();
        mkdir($dir . '/src');
        file_put_contents($dir . '/src/a.php', "<?php
f(1, 2);
");
        file_put_contents($dir . '/r.json', json_encode(['files' => ['src/a.php' => ['messages' => [[
            'message' => 'Call to f() passes 2 positional arguments.', 'line' => 2, 'identifier' => 'namedArguments.required',
            'metadata' => ['params' => ['a', 'b'], 'start' => 6, 'end' => 12, 'nodeClass' => FuncCall::class, 'callee' => 'f()'],
        ]]]]]));

        $out = [];
        $code = $this->command($out)->run(["--project={$dir}", "--json={$dir}/r.json", '--path=src', '--format=json', '--dry-run']);
        $this->assertSame(0, $code);
        $this->assertSame("<?php
f(1, 2);
", file_get_contents($dir . '/src/a.php'));
        $this->assertContains('Fixing 1 file(s) with named-argument errors...', $out);
        $this->assertContains('[1/1] src/a.php: would fix 1, skipped 0', $out);

        $out = [];
        $this->assertSame(2, $this->command($out)->run(['-x']));
    }

    public function test_method_static_and_nullsafe_fallbacks_are_reported_as_unresolved(): void
    {
        $src = "<?php
\$o->run(1, 2);
Foo::make(1, 2);
\$o?->go(1, 2);
";

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 2, 'Call to run() passes 2 positional arguments.', null, null, null, null, null, 'Foo::run()'),
            new Target('x.php', 3, 'Call to make() passes 2 positional arguments.', null, null, null, null, null, 'Foo::make()'),
            new Target('x.php', 4, 'Call to go() passes 2 positional arguments.', null, null, null, null, null, 'Foo::go()'),
        ]);

        $this->assertCount(3, $result->skipped);
        $this->assertFalse($result->changed());
    }

    // PhpstanReport -----------------------------------------------------------

    public function test_report_rejects_non_phpstan_input(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PhpstanReport::parse('{"foo": 1}');
    }

    public function test_report_with_analysis_errors_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Analysis failed');

        PhpstanReport::parse('{"files":{},"errors":["Analysis failed"]}');
    }

    public function test_a_stale_report_pointing_at_a_different_callee_is_rejected(): void
    {
        $src = "<?php\n\$a->get(1, 2);\n";
        $start = strpos($src, '$a->get');

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 2, 'm', ['first', 'second'], null, $start, $start + 12, MethodCall::class, 'Foo::run()'),
        ]);

        $this->assertFalse($result->changed());
        $this->assertStringContainsString('call not found at the reported position', $result->skipped[0]['reason']);
    }

    public function test_a_report_for_a_function_in_another_namespace_is_rejected(): void
    {
        $src = "<?php\n\\Lib\\send(1, 2);\n\\App\\send(3, 4);\n";
        $lib = strpos($src, '\\Lib');
        $app = strpos($src, '\\App');

        $stale = new Target('x.php', 2, 'm', ['to', 'body'], null, $lib, $lib + 14, FuncCall::class, 'App\\send()');
        $result = (new Fixer())->fix($src, [$stale]);
        $this->assertFalse($result->changed());
        $this->assertStringContainsString('call not found at the reported position', $result->skipped[0]['reason']);

        $current = new Target('x.php', 3, 'm', ['to', 'body'], null, $app, $app + 14, FuncCall::class, 'App\\send()');
        $this->assertStringContainsString('\\App\\send(to: 3, body: 4)', (new Fixer())->fix($src, [$current])->source);
    }

    public function test_a_report_for_a_different_static_class_is_rejected(): void
    {
        $src = "<?php\nBar::make(1, 2);\n";
        $start = strpos($src, 'Bar');

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 2, 'm', ['a', 'b'], null, $start, $start + 14, StaticCall::class, 'Foo::make()'),
        ]);
        $this->assertFalse($result->changed());

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 2, 'm', ['a', 'b'], null, $start, $start + 14, StaticCall::class, 'App\\Models\\Bar::make()'),
        ]);
        $this->assertSame("<?php\nBar::make(a: 1, b: 2);\n", $result->source);
    }

    public function test_imported_aliases_are_resolved_before_comparing_callees(): void
    {
        $src = "<?php\nuse function App\\send as deliver;\nuse App\\Models\\Mailer as M;\ndeliver(1, 2);\nM::make(3, 4);\n";
        $fn = strpos($src, 'deliver(1');
        $st = strpos($src, 'M::make');

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 4, 'm', ['to', 'body'], null, $fn, $fn + 12, FuncCall::class, 'App\\send()'),
            new Target('x.php', 5, 'm', ['a', 'b'], null, $st, $st + 12, StaticCall::class, 'App\\Models\\Mailer::make()'),
        ]);

        $this->assertSame([], $result->skipped);
        $this->assertStringContainsString('deliver(to: 1, body: 2)', $result->source);
        $this->assertStringContainsString('M::make(a: 3, b: 4)', $result->source);

        $stale = (new Fixer())->fix($src, [
            new Target('x.php', 4, 'm', ['to', 'body'], null, $fn, $fn + 12, FuncCall::class, 'Other\\send()'),
        ]);
        $this->assertFalse($stale->changed());
    }

    public function test_a_report_using_the_alias_as_written_is_accepted(): void
    {
        $src = "<?php\nuse function App\\send as deliver;\ndeliver(1, 2);\n";
        $fn = strpos($src, 'deliver(1');

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 3, 'm', ['to', 'body'], null, $fn, $fn + 12, FuncCall::class, 'deliver()'),
        ]);

        $this->assertStringContainsString('deliver(to: 1, body: 2)', $result->source);
    }

    public function test_imports_are_scoped_to_their_namespace_block(): void
    {
        $src = "<?php\nnamespace A { use One\\Mailer; Mailer::make(1, 2); }\nnamespace B { use Two\\Mailer; Mailer::make(3, 4); }\n";
        $a = strpos($src, 'Mailer::make(1');
        $b = strpos($src, 'Mailer::make(3');

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 2, 'm', ['x', 'y'], null, $a, $a + 17, StaticCall::class, 'One\\Mailer::make()'),
            new Target('x.php', 3, 'm', ['x', 'y'], null, $b, $b + 17, StaticCall::class, 'One\\Mailer::make()'),
        ]);

        $this->assertStringContainsString('Mailer::make(x: 1, y: 2)', $result->source);
        $this->assertStringContainsString('Mailer::make(3, 4)', $result->source);
    }

    public function test_class_imports_do_not_rename_unqualified_functions(): void
    {
        $src = "<?php\nuse Vendor\\Mailer as send;\nsend(1, 2);\n";
        $fn = strpos($src, 'send(1');

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 3, 'm', ['to', 'body'], null, $fn, $fn + 9, FuncCall::class, 'send()'),
        ]);

        $this->assertStringContainsString('send(to: 1, body: 2)', $result->source);
    }

    public function test_a_matching_callee_at_the_reported_position_is_still_fixed(): void
    {
        $src = "<?php\n\$a->run(1, 2);\n";
        $start = strpos($src, '$a->run');

        $result = (new Fixer())->fix($src, [
            new Target('x.php', 2, 'm', ['first', 'second'], null, $start, $start + 12, MethodCall::class, 'Foo::run()'),
        ]);

        $this->assertSame("<?php\n\$a->run(first: 1, second: 2);\n", $result->source);
    }

    public function test_fallback_does_not_assume_the_global_function_when_it_could_be_shadowed(): void
    {
        $shadowed = "<?php\nnamespace App;\nfunction hash(\$x, \$y) {}\nhash(1, 2);\n";
        $result = (new Fixer())->fix($shadowed, [
            new Target('x.php', 4, 'Call to hash() passes 2 positional arguments.', null, null, null, null, null, 'hash()'),
        ]);
        $this->assertFalse($result->changed());
        $this->assertStringContainsString('cannot prove', $result->skipped[0]['reason']);

        $imported = "<?php\nuse function Lib\\hash;\nhash(1, 2);\n";
        $result = (new Fixer())->fix($imported, [
            new Target('x.php', 3, 'Call to hash() passes 2 positional arguments.', null, null, null, null, null, 'hash()'),
        ]);
        $this->assertFalse($result->changed());

        $qualified = "<?php\nnamespace App;\n\\hash('sha256', 'x');\n";
        $result = (new Fixer())->fix($qualified, [
            new Target('x.php', 3, 'Call to hash() passes 2 positional arguments.', null, null, null, null, null, 'hash()'),
        ]);
        $this->assertSame("<?php\nnamespace App;\n\\hash(algo: 'sha256', data: 'x');\n", $result->source);
    }

    // NamedArgs::all ----------------------------------------------------------

    public function test_all_still_runs_phpstan_fix_when_the_fixer_fails_then_rethrows(): void
    {
        $project = $this->createTempDir();
        $log = $project . DIRECTORY_SEPARATOR . 'phpstan.log';
        $this->createLoggingBatch($project . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $this->scriptName('phpstan'), $log);
        chdir($project);

        $event = $this->createEvent($project . DIRECTORY_SEPARATOR . 'vendor', ['--json=' . $project . '/missing.json'], $this->createIoCollector());

        try {
            NamedArgs::all($event);
            $this->fail('Expected the fixer failure to be rethrown.');
        } catch (RuntimeException) {
            // expected: the fixer exits non-zero on an unreadable report
        }

        $this->assertSame(['analyse --fix --memory-limit=256M'], $this->readLogLines($log));
    }
}
