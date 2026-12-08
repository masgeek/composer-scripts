# Named-arguments fixer

Rewrites positional arguments to named arguments for PHPStan `namedArguments.required` errors
(the custom `EnforceNamedArgumentsRule`). Parameter names come from PHPStan itself, so framework,
facade and internal calls resolve correctly. Calls that cannot be resolved safely are reported, never guessed.

Works on PHP 8.2 – 8.4 (the test suite needs PHP 8.4 because of PHPUnit 13).

## How it works

1. The rule attaches metadata to each error: resolved parameter names, the call's file offsets and node class.
2. PHPStan's built-in JSON formatter drops metadata, so `Masgeek\ComposerScripts\NamedArgs\ErrorFormatter`
   emits the same JSON plus a `metadata` key (`--error-format=namedArgs`).
3. `scripts/fix-named-args.php` runs PHPStan (or reads a saved report), locates each call with
   `nikic/php-parser` by byte offset, and inserts `name: ` before each positional argument.
   Nothing else in the file changes (formatting, comments, CRLF are untouched). The result is re-parsed and
   `php -l` checked before anything is written.

Skipped and reported: spread (`...$a`), variadic parameters, first-class callables, dynamic callees,
callees whose class cannot be determined, and ambiguous callees (e.g. a union type whose members name the
parameter differently).

## Wiring it into a project

`composer.json`:

```json
"scripts": {
    "fix:named-args": "Masgeek\\ComposerScripts\\NamedArgs::fix"
}
```

(Injected automatically by the plugin when the script is not already defined.)

`phpstan.neon`:

```neon
services:
    errorFormatter.namedArgs:
        class: Masgeek\ComposerScripts\NamedArgs\ErrorFormatter
    -
        class: App\PHPStan\Rules\EnforceNamedArgumentsRule
        arguments:
            minimumArgCount: 2
            allowedFunctions: [...]
            reflectionProvider: @PHPStan\Reflection\ReflectionProvider
        tags:
            - phpstan.rules.rule
```

Rule changes (`EnforceNamedArgumentsRule`):

```php
use Masgeek\ComposerScripts\NamedArgs\ParameterResolver;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PHPStan\Reflection\ReflectionProvider;

public function __construct(
    private readonly int $minimumArgCount,
    private readonly array $allowedFunctions,
    private readonly ReflectionProvider $reflectionProvider,
) {}

// processNode(): also accept NullsafeMethodCall (alongside MethodCall) in the instanceof check,
// resolveCallableName() and buildLabel(), then:
RuleErrorBuilder::message(...)
    ->identifier('namedArguments.required')
    ->tip('...')
    ->metadata((new ParameterResolver($this->reflectionProvider))->metadata($node, $scope, $label))
    ->build();
```

## Usage

```bash
composer fix:named-args -- --dry-run            # report only
composer fix:named-args                         # fix everything
composer fix:named-args -- --path=app/Http      # limit to a path
php vendor/bin/phpstan analyse --error-format=namedArgs > report.json
composer fix:named-args -- --json=report.json   # reuse a saved report
```

Exit code: `0` nothing left, `1` some calls skipped or failed lint, `2` usage/runtime error.

Without metadata (old rule), only PHP built-in functions are resolved (via reflection); everything else is reported.
