<?php

namespace Masgeek\ComposerScripts\Tests\Fixtures\Phpstan;

use Masgeek\ComposerScripts\NamedArgs\ParameterResolver;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Minimal stand-in for a project's "use named arguments" rule. Used only by the end-to-end test
 * that runs real PHPStan through ParameterResolver and ErrorFormatter.
 *
 * @implements Rule<Node\Expr\CallLike>
 */
final class NamedArgsRule implements Rule
{
    public function __construct(private readonly ReflectionProvider $reflectionProvider) {}

    public function getNodeType(): string
    {
        return Node\Expr\CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!($node instanceof FuncCall || $node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall)) {
            return [];
        }

        $positional = array_filter($node->getArgs(), fn ($a) => $a->name === null);

        if (count($positional) < 2 || $node->isFirstClassCallable()) {
            return [];
        }

        $callee = $node->name instanceof Node\Name ? $node->name->toString() . '()' : (($node->name instanceof Node\Identifier ? $node->name->name : '?') . '()');

        return [
            RuleErrorBuilder::message("Call to {$callee} passes " . count($positional) . ' positional arguments.')
                ->identifier('namedArguments.required')
                ->metadata((new ParameterResolver($this->reflectionProvider))->metadata($node, $scope, $callee))
                ->build(),
        ];
    }
}
