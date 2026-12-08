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
    /** @var array{namespaced: bool, functions: array<string, true>, imports: array<string, true>} */
    private array $scope = ['namespaced' => false, 'functions' => [], 'imports' => []];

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
     * The reported callee ('hash()', 'Foo::run()') must name the same function/method as the node at the offsets,
     * otherwise the report is stale and the call at those offsets is a different one.
     */
    private function sameCallee(Node $call, ?string $callee): bool
    {
        if ($callee === null || $callee === '') {
            return true;
        }

        $expected = strtolower(preg_replace('/\(\)$/', '', substr(strrchr('\\' . str_replace(['::', '->'], '\\', $callee), '\\'), 1)) ?? '');

        $actual = match (true) {
            $call instanceof FuncCall => $call->name instanceof Name ? $call->name->getLast() : null,
            $call instanceof MethodCall, $call instanceof NullsafeMethodCall, $call instanceof StaticCall => $call->name instanceof Identifier ? $call->name->name : null,
            default => null,
        };

        return $actual === null || $expected === '' || strtolower($actual) === $expected;
    }

    /**
     * @param  array<Node>  $ast
     * @return array{namespaced: bool, functions: array<string, true>, imports: array<string, true>}
     */
    private function scopeOf(array $ast): array
    {
        $visitor = new class extends NodeVisitorAbstract
        {
            public bool $namespaced = false;

            /** @var array<string, true> */
            public array $functions = [];

            /** @var array<string, true> */
            public array $imports = [];

            public function enterNode(Node $node)
            {
                if ($node instanceof Node\Stmt\Namespace_ && $node->name !== null) {
                    $this->namespaced = true;
                } elseif ($node instanceof Node\Stmt\Function_) {
                    $this->functions[strtolower($node->name->name)] = true;
                } elseif ($node instanceof Node\Stmt\Use_ && $node->type === Node\Stmt\Use_::TYPE_FUNCTION) {
                    foreach ($node->uses as $use) {
                        $this->imports[strtolower($use->getAlias()->name)] = true;
                    }
                } elseif ($node instanceof Node\Stmt\GroupUse) {
                    foreach ($node->uses as $use) {
                        if ($node->type === Node\Stmt\Use_::TYPE_FUNCTION || $use->type === Node\Stmt\Use_::TYPE_FUNCTION) {
                            $this->imports[strtolower($use->getAlias()->name)] = true;
                        }
                    }
                }

                return null;
            }
        };

        (new NodeTraverser($visitor))->traverse($ast);

        return ['namespaced' => $visitor->namespaced, 'functions' => $visitor->functions, 'imports' => $visitor->imports];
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
