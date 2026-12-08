<?php

namespace Masgeek\ComposerScripts\NamedArgs;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeCombinator;

/**
 * PHPStan-side helper: resolves the parameter names a call's positional arguments map to.
 *
 * Meant to be used from a PHPStan rule, which attaches the result to its error via
 * `RuleErrorBuilder::metadata()`; {@see ErrorFormatter} then exposes it to the fixer.
 * Only loaded inside a PHPStan run.
 */
final class ParameterResolver
{
    public function __construct(private readonly ReflectionProvider $reflectionProvider) {}

    /**
     * @return array{params: list<string>|null, reason: string|null, start: int, end: int, nodeClass: class-string}
     */
    public function metadata(FuncCall|MethodCall|NullsafeMethodCall|StaticCall $call, Scope $scope, string $callee): array
    {
        $reason = null;
        $params = $this->resolve($call, $scope, $reason);

        return [
            'params' => $params,
            'reason' => $reason,
            'callee' => $callee,
            'start' => $call->getStartFilePos(),
            'end' => $call->getEndFilePos(),
            'nodeClass' => $call::class,
        ];
    }

    /**
     * @return list<string>|null
     */
    private function resolve(FuncCall|MethodCall|NullsafeMethodCall|StaticCall $call, Scope $scope, ?string &$reason): ?array
    {
        if ($call->isFirstClassCallable()) {
            $reason = 'first-class callable syntax';

            return null;
        }

        $args = $call->getArgs();

        foreach ($args as $arg) {
            if ($arg->unpack) {
                $reason = 'call uses argument unpacking';

                return null;
            }
        }

        $positional = count(array_filter($args, fn (Arg $a) => $a->name === null));

        $lists = [];

        if ($call instanceof FuncCall) {
            if (!$call->name instanceof Name) {
                $reason = 'dynamic function name';

                return null;
            }
            if (!$this->reflectionProvider->hasFunction($call->name, $scope)) {
                $reason = 'function not found by PHPStan';

                return null;
            }
            $function = $this->reflectionProvider->getFunction($call->name, $scope);
            $lists[$function->getName() . '()'] = $this->names(
                ParametersAcceptorSelector::selectFromArgs($scope, $args, $function->getVariants()),
                $positional,
                $reason,
            );
        } else {
            if (!$call->name instanceof Identifier) {
                $reason = 'dynamic method name';

                return null;
            }

            $methodName = $call->name->name;

            if ($call instanceof StaticCall) {
                $type = $call->class instanceof Name
                    ? new ObjectType($scope->resolveName($call->class))
                    : $scope->getType($call->class)->getObjectTypeOrClassStringObjectType();
            } else {
                $type = TypeCombinator::removeNull($scope->getType($call->var));
            }

            $classes = $type->getObjectClassReflections();

            if ($classes === []) {
                $reason = 'callee class could not be determined';

                return null;
            }

            foreach ($classes as $class) {
                if (!$class->hasMethod($methodName)) {
                    $reason = "{$class->getDisplayName()}::{$methodName}() not found by PHPStan";

                    return null;
                }

                $method = $class->getMethod($methodName, $scope);
                $lists[$class->getDisplayName() . '::' . $methodName . '()'] = $this->names(
                    ParametersAcceptorSelector::selectFromArgs($scope, $args, $method->getVariants()),
                    $positional,
                    $reason,
                );
            }
        }

        foreach ($lists as $names) {
            if ($names === null) {
                return null;
            }
        }

        $unique = array_unique(array_map(fn ($n) => implode(',', $n), $lists));

        if (count($unique) > 1) {
            $reason = 'ambiguous callee: ' . implode(' vs ', array_map(
                fn ($k, $n) => $k . '(' . implode(', ', $n) . ')',
                array_keys($lists),
                $lists,
            ));

            return null;
        }

        return array_values(reset($lists));
    }

    /**
     * @return list<string>|null
     */
    private function names(object $acceptor, int $positional, ?string &$reason): ?array
    {
        $names = [];

        foreach ($acceptor->getParameters() as $i => $parameter) {
            if ($parameter->isVariadic()) {
                if ($i < $positional) {
                    $reason = 'argument maps to a variadic parameter';

                    return null;
                }

                break;
            }
            $names[] = $parameter->getName();
        }

        if (count($names) < $positional) {
            $reason = 'more arguments than parameters';

            return null;
        }

        return $names;
    }
}
