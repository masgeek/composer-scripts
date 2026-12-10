# Development guide

Everything you need to work on `masgeek/composer-scripts` itself. For using the package, see the [README](../README.md).

## Contents

- [Requirements](#requirements)
- [Getting started](#getting-started)
- [Running the tests](#running-the-tests)
- [Trying your changes in a real project](#trying-your-changes-in-a-real-project-local-symlink)
- [How the package is organised](#how-the-package-is-organised)
- [Adding or changing a script](#adding-or-changing-a-script)
- [Working on the named-arguments fixer](#working-on-the-named-arguments-fixer)
- [Writing tests](#writing-tests)
- [Branches, pull requests and releases](#branches-pull-requests-and-releases)

## Requirements

- PHP **8.2 – 8.5**
- Composer **2.x**
- Xdebug or PCOV, only for coverage

## Getting started

```bash
git clone git@github.com:masgeek/composer-scripts.git
cd composer-scripts
composer install
composer test
```

There are no lint or format scripts in this repository. PHPStan is a dev dependency only because the
named-arguments integration tests run it.

## Running the tests

```bash
composer test                          # PHPUnit, no coverage
composer test -- --filter=SomeTest     # one test or class (arguments after -- go to PHPUnit)
composer test -- tests/PluginTest.php  # one file
composer test:coverage                 # text report + coverage/clover.xml (needs Xdebug or PCOV)
```

CI runs `composer test` on PHP 8.2, 8.3, 8.4 and 8.5 with PHPUnit 11, 12 and 13 respectively (the
`phpunit/phpunit` constraint is a range). Avoid PHPUnit APIs that are missing from any of those versions.

## Trying your changes in a real project (local symlink)

Point a consuming project at your local checkout with a Composer
[`path` repository](https://getcomposer.org/doc/05-repositories.md#path). Composer symlinks the package into
`vendor/`, so edits here take effect immediately with no reinstall.

In the **consuming project's** `composer.json`:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "D:/dev/php/composer-scripts",
            "options": { "symlink": true }
        }
    ],
    "require-dev": {
        "masgeek/composer-scripts": "*@dev"
    },
    "config": {
        "allow-plugins": {
            "masgeek/composer-scripts": true
        }
    }
}
```

`url` is the absolute path to your local checkout (adjust it to where you cloned it; use forward slashes on
Windows, and `/home/you/composer-scripts`-style paths elsewhere). Then install it:

```bash
composer update masgeek/composer-scripts
```

Verify the link:

```bash
composer show masgeek/composer-scripts    # "source" should show the local path
composer scripts                          # the plugin's scripts should be listed
```

Notes:

- PHP changes under `src/` apply instantly. Changes to this package's `composer.json` (for example `require` or
  `autoload`) are only picked up after re-running `composer update masgeek/composer-scripts`.
- On Windows, creating symlinks needs Developer Mode or an elevated shell. If Composer cannot symlink it falls
  back to copying the files, and you must re-run `composer update masgeek/composer-scripts` after every change.
- To switch back to the released version, remove the `repositories` entry and run
  `composer update masgeek/composer-scripts`.
- Do not commit the `path` repository to the consuming project.

## How the package is organised

- **`src/Plugin.php`** is a Composer plugin. `activate()` merges its `DEFAULT_SCRIPTS` map into the root
  package's scripts at runtime; nothing is written to disk. A script name the consumer already defines is never
  overwritten.
- **`src/{Testing,CodeQuality,Deps,DevServer,Hooks,NamedArgs}.php`** are static `method(Event $event)` callbacks
  that those scripts point at. Each shells out to a vendor binary through **`src/Support/Runner.php`**
  (`run`, `bin`, `requireBin`, `args`), which handles Windows `.bat`/`.cmd` wrappers, forwards extra arguments
  given after `--`, and throws `RuntimeException` on a non-zero exit so script chains stop.
- Each external tool (Pest, Pint, PHPStan, Rector, …) is only needed when its own script runs, so none of them is a
  hard `require` of this package.
- **`scripts.json`** is the copy-paste file for projects that wire scripts manually instead of using the plugin.

## Adding or changing a script

Adding or renaming a script means updating three places together:

1. `Plugin::DEFAULT_SCRIPTS` in [`src/Plugin.php`](../src/Plugin.php)
2. [`scripts.json`](../scripts.json)
3. The table in the README's [All available scripts](../README.md#all-available-scripts)

If the script has a callback, add the static method to the matching class, use `Runner` to run the tool, and add
a test (see [Writing tests](#writing-tests)). Removing a script is a breaking change: record it in the README's
upgrade notes.

## Working on the named-arguments fixer

This is the one non-trivial subsystem. The flow is `src/NamedArgs.php` → `scripts/fix-named-args.php` →
`src/NamedArgs/*`:

1. A consumer's PHPStan rule attaches metadata (parameter names, byte offsets, node class, callee) to
   `namedArguments.required` errors. `ParameterResolver` builds that metadata inside the consumer's rule.
2. `ErrorFormatter` (`--error-format=namedArgs`) re-emits PHPStan's JSON plus that metadata.
3. `Command` runs PHPStan (or reads a saved report), `PhpstanReport` parses it into `Target`s, and `Fixer` locates
   each call with `nikic/php-parser` by byte offset and inserts `name: ` before positional arguments.
4. Every rewritten file is re-parsed and `php -l` checked before it is written.

Rules to preserve:

- Change only the inserted `name: ` bytes; formatting, comments and line endings must stay untouched.
- Unresolvable or ambiguous calls (spread, variadics, dynamic callees, first-class callables, mismatched
  class or namespace qualifiers, unknown imports) are **reported, never guessed**.
- Callee comparison resolves `use` and `use function` aliases per namespace block, and accepts a name as written
  or as resolved.

User-facing behaviour is documented in [named-args-fixer.md](named-args-fixer.md).

## Writing tests

- All tests live in `tests/` in a single `Unit` suite. Extend `tests/TestCase.php`: it builds Composer
  `Event`/`Composer` doubles, creates temp directories, and restores the working directory, `PATH` and `DEV_PORT`
  after every test.
- Scripts that shell out are tested by putting fake vendor binaries on `PATH` (a logging `.bat`/shell wrapper),
  not by running the real tools.
- `src/NamedArgs/ErrorFormatter.php` and `ParameterResolver.php` only load inside a PHPStan subprocess, so they are
  excluded from line coverage in `phpunit.xml`. `tests/PhpstanIntegrationTest.php` exercises them with a real
  PHPStan using `tests/Fixtures/Phpstan/`.
- CI runs on Ubuntu but the package is also used on Windows. Avoid hard-coded path separators and anything that relies on blocking reads from
  non-blocking pipes.

## Branches, pull requests and releases

- Open pull requests against **`develop`**. CI (`UnitTests`) must pass on every PHP version in the matrix.
- Use conventional-style titles (`feat(fixer): …`, `fix: …`, `docs: …`); they feed the changelog.
- When `develop` is green, an automated **Next release** pull request (`develop` → `main`) is created or updated.
  Merging it starts a release: a passing `UnitTests` run on `main` tags the next version and publishes a GitHub
  release with generated notes.
- Dependency updates arrive from Dependabot and Renovate.
