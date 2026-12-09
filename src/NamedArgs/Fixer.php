<?php

namespace Masgeek\ComposerScripts\NamedArgs;

use PhpParser\Error as ParseError;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use ReflectionException;
use ReflectionFunction;

/**
 * Inserts `name: ` before the positional arguments of calls PHPStan reported.
 *
 * Only insertions at argument start offsets are made, so every other byte of the
 * file (formatting, comments, line endings) is left exactly as it was.
 */
final class Fixer
{
    /** @var array{namespaced: bool, functions: array<string, true>, imports: array<string, string>, classes: array<string, string>} */
    private array $scope = ['namespaced' => false, 'functions' => [], 'imports' => [], 'classes' => [], 'blocks' => []];

    /** @var array{imports: array<string, string>, classes: array<string, string>} imports in effect at the call being compared */
    private array $block = ['imports' => [], 'classes' => []];

    /**
     * @param  list<Target>  $targets
     */
    public function fix(string $source, array $targets): FixResult
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();

        try {
            $ast = $parser->parse($source) ?? [];
        } catch (ParseError $e) {
            return new FixResult($source, [], $this->skipAll($targets, 'file does not parse: ' . $e->getMessage()));
        }

        $calls = $this->collectCalls($ast);
        $this->scope = $this->scopeOf($ast);

        /** @var array<int, string> $insertions offset => text */
        $insertions = [];
        $fixed = [];
        $skipped = [];
        $seen = [];

        foreach ($targets as $target) {
            $why = null;
            $call = $this->locate($target, $calls, $why);

            if ($call === null) {
                $skipped[] = ['target' => $target, 'reason' => (string) $why];

                continue;
            }

            $key = $call->getStartFilePos() . ':' . $call->getEndFilePos() . ':' . $this->family($call::class);

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $edits = $this->plan($target, $call, $why);

            if ($edits === null) {
                $skipped[] = ['target' => $target, 'reason' => (string) $why];

                continue;
            }

            foreach ($edits as $offset => $text) {
                $insertions[$offset] = $text;
            }
            $fixed[] = $target;
        }

        if ($insertions === []) {
            return new FixResult($source, [], $skipped);
        }

        krsort($insertions);

        $result = $source;
        foreach ($insertions as $offset => $text) {
            $result = substr_replace($result, $text, $offset, 0);
        }

        try {
            $parser->parse($result);
        } catch (ParseError $e) {
            return new FixResult(
                $source,
                [],
                array_merge($skipped, $this->skipAll($fixed, 'rewrite produced invalid PHP: ' . $e->getMessage())),
            );
        }

        return new FixResult($result, $fixed, $skipped);
    }

    /**
     * @param  array<Node>  $ast
     * @return list<FuncCall|MethodCall|NullsafeMethodCall|StaticCall>
     */
    private function collectCalls(array $ast): array
    {
        $visitor = new class extends NodeVisitorAbstract
        {
            /** @var list<FuncCall|MethodCall|NullsafeMethodCall|StaticCall> */
            public array $calls = [];

            public function enterNode(Node $node)
            {
                if ($node instanceof FuncCall || $node instanceof MethodCall
                    || $node instanceof NullsafeMethodCall || $node instanceof StaticCall) {
                    $this->calls[] = $node;
                }

                return null;
            }
        };

        $traverser = new NodeTraverser($visitor);
        $traverser->traverse($ast);

        return $visitor->calls;
    }

    /**
     * @param  list<FuncCall|MethodCall|NullsafeMethodCall|StaticCall>  $calls
     */
    private function locate(Target $target, array $calls, ?string &$why): FuncCall|MethodCall|NullsafeMethodCall|StaticCall|null
    {
        if ($target->start !== null && $target->end !== null) {
            foreach ($calls as $call) {
                if ($call->getStartFilePos() === $target->start
                    && $call->getEndFilePos() === $target->end
                    && ($target->nodeClass === null || $this->family($call::class) === $this->family($target->nodeClass))
                    && $this->sameCallee($call, $target->callee)) {
                    return $call;
                }
            }
            $why = 'call not found at the reported position (file changed since analysis?)';

            return null;
        }

        $candidates = array_values(array_filter(
            $calls,
            fn ($call) => $call->getStartLine() === $target->line && $this->labelOf($call) === $target->callee,
        ));

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        $why = $candidates === []
            ? 'no matching call on line ' . $target->line
            : 'ambiguous: ' . count($candidates) . ' matching calls on line ' . $target->line;

        return null;
    }

    /**
     * @return array<int, string>|null Insertions keyed by offset, or null when the call must be skipped.
     */
    private function plan(Target $target, FuncCall|MethodCall|NullsafeMethodCall|StaticCall $call, ?string &$why): ?array
    {
        $args = $call->args;

        foreach ($args as $arg) {
            if (!$arg instanceof Arg) {
                $why = 'first-class callable syntax';

                return null;
            }
            if ($arg->unpack) {
                $why = 'call uses argument unpacking';

                return null;
            }
        }

        /** @var list<Arg> $args */
        $positional = array_values(array_filter($args, fn (Arg $a) => $a->name === null));

        if ($positional === []) {
            $why = 'no positional arguments';

            return null;
        }

        $params = $target->params;

        if ($params === null) {
            if ($target->reason !== null) {
                $why = $target->reason;

                return null;
            }

            if ($target->start === null && $call instanceof FuncCall && $call->name instanceof Name) {
                $params = $this->isProvablyGlobal($call->name)
                    ? $this->internalFunctionParams($call->name->toString(), $why)
                    : null;
                $why ??= 'cannot prove the call targets the global function (namespace, import or local definition)';
            } else {
                $why = 'no parameter metadata available (is the PHPStan rule emitting metadata?)';
            }

            if ($params === null) {
                return null;
            }
        }

        if (count($params) < count($positional)) {
            $why = 'resolved ' . count($params) . ' parameter names for ' . count($positional) . ' arguments';

            return null;
        }

        $used = [];
        foreach ($args as $arg) {
            if ($arg->name !== null) {
                $used[$arg->name->toString()] = true;
            }
        }

        $edits = [];
        foreach ($positional as $i => $arg) {
            $name = $params[$i];

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1 || isset($used[$name])) {
                $why = "unusable parameter name '{$name}'";

                return null;
            }
            $used[$name] = true;
            $edits[$arg->getStartFilePos()] = $name . ': ';
        }

        return $edits;
    }

    /**
     * The reported callee ('hash()', 'App\send()', 'Foo::run()') must name the same function/method, and the same
     * namespace or class when both sides state one, as the node at the offsets; otherwise the report is stale.
     */
    private function sameCallee(Node $call, ?string $callee): bool
    {
        if ($callee === null || $callee === '') {
            return true;
        }

        $callee = (string) preg_replace('/\(\)$/', '', $callee);

        if (str_contains($callee, '::')) {
            [$expectedQualifier, $expectedName] = explode('::', $callee, 2);
        } elseif (str_contains($callee, '->')) {
            [$expectedQualifier, $expectedName] = ['', substr($callee, (int) strrpos($callee, '->') + 2)];
        } else {
            $callee = ltrim($callee, '\\');
            $pos = strrpos($callee, '\\');
            [$expectedQualifier, $expectedName] = $pos === false ? ['', $callee] : [substr($callee, 0, $pos), substr($callee, $pos + 1)];
        }

        $actualQualifier = '';
        $actualName = null;

        $this->block = $this->blockAt($call->getStartFilePos());

        if ($call instanceof FuncCall && $call->name instanceof Name) {
            // The rule may report the name as written (`deliver()`) or resolved (`App\send()`); accept either.
            $written = ltrim($call->name->toString(), '\\');
            $wpos = strrpos($written, '\\');
            [$writtenQualifier, $writtenName] = $wpos === false ? ['', $written] : [substr($written, 0, $wpos), substr($written, $wpos + 1)];

            if ($expectedName !== '' && strtolower($writtenName) === strtolower($expectedName)
                && $this->qualifiersAgree($writtenQualifier, ltrim($expectedQualifier, '\\'))) {
                return true;
            }

            $full = $this->resolveFunctionName($call->name);
            $pos = strrpos($full, '\\');
            [$actualQualifier, $actualName] = $pos === false ? ['', $full] : [substr($full, 0, $pos), substr($full, $pos + 1)];
        } elseif (($call instanceof MethodCall || $call instanceof NullsafeMethodCall || $call instanceof StaticCall) && $call->name instanceof Identifier) {
            $actualName = $call->name->name;
            if ($call instanceof StaticCall && $call->class instanceof Name && !in_array(strtolower($call->class->toString()), ['self', 'static', 'parent'], true)) {
                $actualQualifier = $this->resolveClassName($call->class);
            }
        }

        if ($actualName === null || $expectedName === '') {
            return true;
        }

        if (strtolower($actualName) !== strtolower($expectedName)) {
            return false;
        }

        return $this->qualifiersAgree($actualQualifier, ltrim($expectedQualifier, '\\'));
    }

    /** Expand `use function A\\b as c;` aliases and `use A as B;` namespace aliases to the name PHPStan reports. */
    private function resolveFunctionName(Name $name): string
    {
        if ($name->isFullyQualified()) {
            return ltrim($name->toString(), '\\');
        }

        $key = strtolower($name->toString());

        if ($name->isUnqualified()) {
            // Only `use function` imports apply; class/namespace aliases never rename an unqualified function.
            return $this->block['imports'][$key] ?? $name->toString();
        }

        return $this->resolveClassName($name);
    }

    /** @return array{imports: array<string, string>, classes: array<string, string>} */
    private function blockAt(?int $pos): array
    {
        $blocks = $this->scope['blocks'];

        for ($i = count($blocks) - 1; $pos !== null && $i >= 0; $i--) {
            if ($pos >= $blocks[$i]['start'] && $pos <= $blocks[$i]['end']) {
                return $blocks[$i];
            }
        }

        return ['imports' => [], 'classes' => []];
    }

    private function resolveClassName(Name $name): string
    {
        $text = ltrim($name->toString(), '\\');

        if ($name->isFullyQualified()) {
            return $text;
        }

        $segments = explode('\\', $text, 2);
        $first = strtolower($segments[0]);

        if (isset($this->block['classes'][$first])) {
            return $this->block['classes'][$first] . (isset($segments[1]) ? '\\' . $segments[1] : '');
        }

        return $text;
    }

    /**
     * Qualifiers may be written short (imports/aliases) on one side, so one must be a trailing
     * segment sequence of the other; unrelated namespaces or classes do not agree.
     */
    private function qualifiersAgree(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return true;
        }

        $a = '\\' . strtolower($a);
        $b = '\\' . strtolower($b);

        return str_ends_with($a, $b) || str_ends_with($b, $a);
    }

    /**
     * @param  array<Node>  $ast
     * @return array{namespaced: bool, functions: array<string, true>, imports: array<string, string>, classes: array<string, string>, blocks: list<array{start: int, end: int, imports: array<string, string>, classes: array<string, string>}>}
     */
    private function scopeOf(array $ast): array
    {
        $visitor = new class extends NodeVisitorAbstract
        {
            public bool $namespaced = false;

            /** @var array<string, true> */
            public array $functions = [];

            /** @var array<string, string> alias => fully qualified function name */
            public array $imports = [];

            /** @var array<string, string> alias => fully qualified class/namespace name */
            public array $classes = [];

            /** @var list<array{start: int, end: int, imports: array<string, string>, classes: array<string, string>}> */
            public array $blocks = [['start' => 0, 'end' => PHP_INT_MAX, 'imports' => [], 'classes' => []]];

            private int $current = 0;

            public function leaveNode(Node $node)
            {
                if ($node instanceof Node\Stmt\Namespace_) {
                    $this->current = 0;
                }

                return null;
            }

            private function import(int $type, Node\UseItem $use, string $prefix = ''): void
            {
                $full = ($prefix !== '' ? $prefix . '\\' : '') . $use->name->toString();
                $alias = strtolower($use->getAlias()->name);

                if ($type === Node\Stmt\Use_::TYPE_FUNCTION) {
                    $this->imports[$alias] = $full;
                    $this->blocks[$this->current]['imports'][$alias] = $full;
                } elseif ($type === Node\Stmt\Use_::TYPE_NORMAL) {
                    $this->classes[$alias] = $full;
                    $this->blocks[$this->current]['classes'][$alias] = $full;
                }
            }

            public function enterNode(Node $node)
            {
                if ($node instanceof Node\Stmt\Namespace_) {
                    $this->blocks[] = ['start' => $node->getStartFilePos(), 'end' => $node->getEndFilePos(), 'imports' => [], 'classes' => []];
                    $this->current = count($this->blocks) - 1;
                    $this->namespaced = $this->namespaced || $node->name !== null;
                } elseif ($node instanceof Node\Stmt\Function_) {
                    $this->functions[strtolower($node->name->name)] = true;
                } elseif ($node instanceof Node\Stmt\Use_) {
                    foreach ($node->uses as $use) {
                        $this->import($node->type, $use);
                    }
                } elseif ($node instanceof Node\Stmt\GroupUse) {
                    foreach ($node->uses as $use) {
                        $this->import($node->type !== Node\Stmt\Use_::TYPE_UNKNOWN ? $node->type : $use->type, $use, $node->prefix->toString());
                    }
                }

                return null;
            }
        };

        (new NodeTraverser($visitor))->traverse($ast);

        return ['namespaced' => $visitor->namespaced, 'functions' => $visitor->functions, 'imports' => $visitor->imports, 'classes' => $visitor->classes, 'blocks' => $visitor->blocks];
    }

    /**
     * Without PHPStan metadata we may only treat a call as the global built-in when nothing in the file
     * could shadow it: it is fully qualified, or the file is not namespaced and defines/imports no such function.
     */
    private function isProvablyGlobal(Name $name): bool
    {
        if ($name->isFullyQualified()) {
            return true;
        }

        $key = strtolower($name->toString());

        if (!$name->isUnqualified()) {
            return false;
        }

        return !$this->scope['namespaced']
            && !isset($this->scope['functions'][$key])
            && !isset($this->scope['imports'][$key]);
    }

    /**
     * Last-resort resolution for PHP built-in functions when PHPStan gave no metadata.
     *
     * @return list<string>|null
     */
    private function internalFunctionParams(string $name, ?string &$why): ?array
    {
        try {
            $fn = new ReflectionFunction(ltrim($name, '\\'));
        } catch (ReflectionException) {
            $why = 'callee could not be resolved';

            return null;
        }

        if (!$fn->isInternal()) {
            $why = 'callee could not be resolved';

            return null;
        }

        $names = [];
        foreach ($fn->getParameters() as $param) {
            if ($param->isVariadic()) {
                $why = 'callee has a variadic parameter';

                return null;
            }
            $names[] = $param->getName();
        }

        return $names;
    }

    /**
     * PHPStan analyses `$a?->b()` as a synthetic MethodCall that shares the positions of the
     * NullsafeMethodCall, so both are treated as the same kind of call.
     */
    private function family(string $class): string
    {
        return $class === NullsafeMethodCall::class ? MethodCall::class : $class;
    }

    private function labelOf(Node $call): string
    {
        if ($call instanceof FuncCall) {
            return $call->name instanceof Name ? $call->name->toString() . '()' : '';
        }
        if ($call instanceof MethodCall || $call instanceof NullsafeMethodCall) {
            return $call->name instanceof Identifier ? '->' . $call->name->name . '()' : '';
        }
        if ($call instanceof StaticCall) {
            return ($call->class instanceof Name ? $call->class->getLast() : '')
                . '::' . ($call->name instanceof Identifier ? $call->name->name . '()' : '');
        }

        return '';
    }

    /**
     * @param  list<Target>  $targets
     * @return list<array{target: Target, reason: string}>
     */
    private function skipAll(array $targets, string $reason): array
    {
        return array_map(fn (Target $t) => ['target' => $t, 'reason' => $reason], $targets);
    }
}
