# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

`masgeek/composer-scripts` is a framework-agnostic **Composer plugin** (`type: composer-plugin`) that injects default script callbacks (test, pint, phpstan, rector, hooks, dev server, named-args fixer) into any project that requires it. PHP 8.2–8.5, Composer 2.x. User-facing docs are in `README.md` and `docs/named-args-fixer.md`.

## Commands

```powershell
composer install
composer test                          # phpunit --no-coverage
composer test -- --filter=SomeTest     # single test / class (args after -- go to phpunit)
composer test -- tests/PluginTest.php  # single file
composer test:coverage                 # needs Xdebug/PCOV; writes coverage/clover.xml
```

There is no lint/format script in this repo itself; PHPStan is a dev dependency only (used by the named-args integration tests). CI (`.github/workflows/unit-test.yml`) runs `composer test` on PHP 8.2–8.5 (PHPUnit 11/12/13 respectively — the `phpunit/phpunit` constraint is a range, so avoid APIs missing from any of them).

## Architecture

- **`src/Plugin.php`** — `activate()` merges the `DEFAULT_SCRIPTS` map into the root package's scripts at runtime (nothing written to disk). A script name already defined by the consumer is never overwritten. **Adding or renaming a script means updating three places in sync:** `Plugin::DEFAULT_SCRIPTS`, `scripts.json` (the copy-paste manual-wiring file), and the README script table.
- **`src/{Testing,CodeQuality,Deps,DevServer,Hooks,NamedArgs}.php`** — static `method(Event $event)` callbacks that the scripts map to. Each shells out to a vendor binary through **`src/Support/Runner.php`** (`run`, `bin`, `requireBin`, `args`), which handles Windows `.bat`/`.cmd` wrappers, forwards extra CLI args after `--`, and throws `RuntimeException` on non-zero exit so script chains abort. Each tool (pest, pint, phpstan, …) is only required when its own script runs, so don't add them as hard `require`s.
- **Named-args fixer** (`src/NamedArgs.php` → `scripts/fix-named-args.php` → `src/NamedArgs/*`) — the one non-trivial subsystem. A consumer's custom PHPStan rule attaches metadata to `namedArguments.required` errors; `NamedArgs\ErrorFormatter` (`--error-format=namedArgs`) re-emits PHPStan's JSON plus that metadata; `PhpstanReport`/`Target`/`Fixer` locate calls with `nikic/php-parser` by byte offset and insert `name: ` before positional args, leaving all other bytes untouched, then re-parse and `php -l` before writing. `ParameterResolver` is used by the consumer's rule to build the metadata. Unresolvable/ambiguous calls (spread, variadics, dynamic callees, mismatched class qualifiers/imports) are reported, never guessed — preserve that conservatism.

## Testing notes

- All tests live in `tests/` under a single `Unit` suite; `tests/TestCase.php` provides Composer `Event`/`Composer` mocks and restores cwd, `PATH` and `DEV_PORT` after each test, plus temp-dir cleanup — extend it.
- `src/NamedArgs/ErrorFormatter.php` and `ParameterResolver.php` are excluded from coverage in `phpunit.xml` because they only load inside a PHPStan subprocess; they are exercised by `tests/PhpstanIntegrationTest.php` using `tests/Fixtures/Phpstan/`.
- Scripts that shell out are tested by faking vendor binaries / `PATH` rather than running the real tools.
