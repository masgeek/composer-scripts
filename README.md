# masgeek/composer-scripts

Reusable, framework-agnostic Composer script callbacks for PHP projects — testing, formatting, static analysis, refactoring, dependency checks, git hooks, and a dev server. Works with Laravel, Symfony, or plain PHP. No framework dependency.

---

## Table of Contents

- [Installation](#installation)
- [How it works](#how-it-works)
- [All available scripts](#all-available-scripts)
- [Passing arguments](#passing-arguments)
- [Overriding a script](#overriding-a-script)
- [Manual wiring](#manual-wiring-opt-out-of-auto-discovery)
- [Scripts reference](#scripts-reference)
  - [Testing](#testing-masgeekcomposerscriptstesting)
  - [Code Quality](#code-quality-masgeekcomposerscriptscodequality)
  - [Rector, PHP compatibility & git hooks](#rector-php-compatibility--git-hooks)
  - [CI & dependency audit](#ci--dependency-audit)
  - [Named-arguments fixer commands](#named-arguments-fixer-commands)
  - [Dev Server](#dev-server-masgeekcomposerscriptsdevserver)
  - [Dependency Analysis](#dependency-analysis-masgeekcomposerscriptsdeps)
- [Extending the package](#extending-the-package)
- [Requirements](#requirements)
- [Upgrading — breaking changes](#upgrading--breaking-changes)
- [Environment variables](#environment-variables)
- [Named-arguments fixer](#named-arguments-fixer)
  - [Setup](#setup-required-once-per-project)
  - [Usage](#usage)
  - [Troubleshooting](#troubleshooting)
- [Development](#development)
  - [Local symlink](#trying-your-changes-in-a-real-project-local-symlink)

---

## Installation

```bash
composer require --dev masgeek/composer-scripts
```

Allow the plugin once in your `composer.json`:

```json
{
    "config": {
        "allow-plugins": {
            "masgeek/composer-scripts": true
        }
    }
}
```

Run `composer install` — every script listed below is immediately available with no further configuration.

---

## How it works

This package is a **Composer plugin**. `Plugin::activate()` is called before any script runs and injects all default callbacks into the root package at runtime. Nothing is written to disk.

**Your definitions always win.** If a script name already exists in your `composer.json`, the plugin skips it entirely. You can override any default or add project-specific steps without touching the package.

---

## All available scripts

Quick-reference of every script injected by the plugin.

| Script | Class::method | Notes |
|--------|--------------|-------|
| `test` | `Testing::run` | pest --bail |
| `test:unit` | `Testing::unit` | pest tests/Unit |
| `test:feature` | `Testing::feature` | pest tests/Feature |
| `test:controllers` | `Testing::controllers` | pest tests/Feature/Http/Controllers |
| `test:services` | `Testing::services` | pest tests/Unit/Services |
| `test:retry` | `Testing::retry` | pest --retry --bail |
| `test:dirty` | `Testing::dirty` | pest --dirty |
| `test:ci` | `Testing::ci` | pest (no bail, all failures reported) |
| `test:file` | `Testing::file` | bare pest, no flags — IDE runner friendly |
| `pest:test` | `Testing::file` | alias for test:file |
| `pest:coverage` | `Testing::coverage` | pest --coverage |
| `pest:coverage:xml` | `Testing::coverageXml` | Clover XML → storage/coverage/coverage.xml |
| `pest:coverage-xml` | `Testing::coverageXml` | alias (dash form) |
| `pint:fix` | `CodeQuality::pintFix` | pint --dirty |
| `pint:fix:all` | `CodeQuality::pintFixAll` | pint (all files) |
| `pint:check` | `CodeQuality::pintCheck` | pint --test |
| `pint:repair` | `CodeQuality::pintRepair` | pint --repair |
| `phpstan:analyse` | `CodeQuality::analyse` | phpstan analyse (memory limit: `--memory-limit`, `PHPSTAN_MEMORY_LIMIT`, default 256M) |
| `phpstan:fix` | `CodeQuality::analyseFix` | phpstan analyse --fix (experimental) |
| `qa` | `CodeQuality::all` | pint:check then phpstan:analyse |
| `phpstan:baseline` | `CodeQuality::baseline` | phpstan analyse --generate-baseline |
| `phpstan:diff` | `CodeQuality::diff` | analyse only PHP files changed vs `--base=REF` (default HEAD) plus untracked |
| `rector:fix` | `CodeQuality::rectorFix` | rector process |
| `rector:check` | `CodeQuality::rectorCheck` | rector process --dry-run |
| `php:compat` | `CodeQuality::phpCompat` | phpcs PHPCompatibility (`PHP_COMPAT_VERSION`, default `8.2-`) |
| `ci` | *(chain)* | `qa`, `test:ci`, `audit` |
| `audit` | *(chain)* | `composer outdated --direct`, then `composer audit` |
| `deps:why` | *(alias)* | `composer why-not` |
| `hooks:install` | `Hooks::install` | git pre-commit hook: `pint:check` + `phpstan:diff` |
| `sonar` | `CodeQuality::sonar` | sonar-scanner |
| `fix:named-args` | `NamedArgs::fix` | rewrite positional → named args for PHPStan `namedArguments.required` errors ² |
| `fix:all` | `NamedArgs::all` | `fix:named-args`, then `phpstan:fix` ² |
| `dev` | `DevServer::serve` | `php -S localhost:$DEV_PORT -t public` (default port 8000) |
| `check-deps` | `Deps::checkUnused` | composer-unused |
| `scripts` | *(alias)* | `composer run-script --list` |

> ² Needs the PHPStan rule + `namedArgs` error formatter; see [Named-arguments fixer](#named-arguments-fixer).

---

## Upgrading — BREAKING CHANGES

The `lint:*` scripts were removed (no deprecated aliases) because they sounded too similar to `pint:*`.
Projects calling them through this plugin must switch to the new names:

| Removed | Use instead |
|---|---|
| `lint:fix` | `pint:fix` |
| `lint:fix-all` | `pint:fix:all` |
| `lint:analyse` | `phpstan:analyse` |
| `lint:check` | `phpstan:analyse` (code style: `pint:check`) |
| `lint:all` | `qa` |

### Laravel scripts removed

This package is now framework-agnostic. All artisan-based scripts and the `Support\Artisan` helper were
removed (no aliases). Use [masgeek/artisan-toolkit](https://github.com/masgeek/artisan-toolkit) or run artisan directly:

| Removed | Replacement |
|---|---|
| `meta:helper`, `meta:ide`, `meta:models`, `meta:all` | `php artisan ide-helper:generate` / `ide-helper:meta` / `ide-helper:models --write` (artisan-toolkit: `ide:helper`) |
| `model:gen` | artisan-toolkit `models:generate` |
| `queue:listen` | artisan-toolkit `queues:listen` |
| `dev:all` | your project's own `dev` script (e.g. `concurrently`) |
| `test:parallel` | `php artisan test --parallel` |
| `test` no longer runs `config:clear` first | run `php artisan config:clear` yourself if needed |
| `dev` no longer uses `artisan serve` | always `php -S`; use `php artisan serve` directly |
| `IdeHelper`, `Support\Artisan` classes | removed |

Also changed: `phpunit/phpunit` is now a range (`^11.5 || ^12.5 || ^13.4`) instead of an exact pin.
Scripts you define yourself in `composer.json` (e.g. your own `lint:check`) are never touched by the plugin.

## Dev Server (`Masgeek\ComposerScripts\DevServer`)

```bash
composer dev                 # php -S localhost:8000 -t public
DEV_PORT=9000 composer dev   # custom port
```

Laravel-specific commands (artisan, queues, IDE helper, model generation) are not part of this package;
see [masgeek/artisan-toolkit](https://github.com/masgeek/artisan-toolkit).

---

## Discovering available scripts

After installing the package, run either of these to see every script available in your project — both those you defined and those injected by the plugin:

```bash
composer run-script --list

# or the short alias injected by this package
composer scripts
```

Scripts defined in your own `composer.json` show a description; plugin-injected ones appear without one:

```
Available scripts:
  setup                     Runs the setup script as defined in composer.json
  dev                       Runs the dev script as defined in composer.json
  test                                           ← injected by plugin
  test:unit                                      ← injected by plugin
  test:feature                                   ← injected by plugin
  pint:fix                                       ← injected by plugin
  phpstan:analyse                                   ← injected by plugin
  ci                                             ← injected by plugin
  ...
```

To add descriptions to plugin scripts (useful for team documentation), define the script
name in your `composer.json` with a `scripts-descriptions` entry:

```json
{
    "scripts-descriptions": {
        "test":         "Run the full test suite",
        "pint:fix":     "Fix formatting on changed files",
        "phpstan:analyse": "Run PHPStan static analysis",
        "ci":           "Style, static analysis, tests and dependency audit"
    }
}
```

---

## Passing arguments

Every command forwards extra arguments passed after `--` to the underlying tool.

```bash
# Run a single test file
composer test -- tests/Feature/SmsControllerTest.php

# Filter by test name
composer test -- --filter=it_sends_an_sms

# Run feature tests and stop on first failure
composer test:feature -- --stop-on-failure

# Re-run failures with verbose output
composer test:retry -- --verbose

# CI run producing a JUnit report
composer test:ci -- --log-junit=build/test-results/junit.xml

# Coverage with a minimum threshold enforced
composer pest:coverage -- --min=80

# Fix only a specific directory
composer pint:fix -- app/Http/Controllers

# Fix a single file
composer pint:fix:all -- app/Services/AuthService.php

# Check formatting for a single path
composer pint:check -- app/Models

# PHPStan at a stricter level
composer phpstan:analyse -- --level=8

# PHPStan on a specific path
composer phpstan:analyse -- app/Services

# PHPStan with a custom config
composer phpstan:analyse -- -c phpstan-strict.neon

# Analyse only files changed against a branch
composer phpstan:diff -- --base=origin/develop

# SonarQube on a specific branch
composer sonar -- -Dsonar.branch.name=develop
```

---

## Overriding a script

Define the script name in your `composer.json` and the plugin leaves it alone. Use this to:

**Add steps before or after the default:**
```json
{
    "scripts": {
        "test": [
            "@php bin/seed-test-data.php",
            "Masgeek\\ComposerScripts\\Testing::run"
        ]
    }
}
```

**Change the port for the dev server:**
```json
{
    "scripts": {
        "dev": [
            "Composer\\Config::disableProcessTimeout",
            "@php -S localhost:8700 -t public"
        ]
    }
}
```

**Replace entirely with a plain shell command:**
```json
{
    "scripts": {
        "sonar": "sonar-scanner -Dsonar.projectKey=my-project"
    }
}
```

---

## Manual wiring (opt-out of auto-discovery)

If you prefer explicit control, copy the entries you need from [`scripts.json`](scripts.json) into your `composer.json`. The class callbacks work identically whether discovered by the plugin or wired manually.

```json
{
    "scripts": {
        "test":          "Masgeek\\ComposerScripts\\Testing::run",
        "pint:fix":      "Masgeek\\ComposerScripts\\CodeQuality::pintFix",
        "phpstan:analyse":  "Masgeek\\ComposerScripts\\CodeQuality::analyse",
        "dev":           "Masgeek\\ComposerScripts\\DevServer::serve"
    }
}
```

---

## Scripts reference

### Testing (`Masgeek\ComposerScripts\Testing`)

Requires [`pestphp/pest`](https://pestphp.com).

```bash
# Full suite — bails on first failure
composer test

# Filter to a single test
composer test -- --filter=SmsServiceTest

# Run a specific file (bare pest, no default flags)
composer test:file -- tests/Feature/Http/Controllers/SmsControllerTest.php

# Unit suite only
composer test:unit

# Feature suite, stop on first failure
composer test:feature -- --stop-on-failure

# Re-run only what failed last time
composer test:retry

# Tests for git-changed files only
composer test:dirty

# Full CI run — no bail, all failures reported
composer test:ci

# CI run with JUnit XML output
composer test:ci -- --log-junit=build/test-results/junit.xml

# HTML coverage report
composer pest:coverage

# Coverage with enforced minimum
composer pest:coverage -- --min=80

# Clover XML for SonarQube
composer pest:coverage:xml
```

---

### Code Quality (`Masgeek\ComposerScripts\CodeQuality`)

Requires [`laravel/pint`](https://github.com/laravel/pint) for formatting and
[`phpstan/phpstan`](https://phpstan.org) for static analysis. Each tool is only
required when its specific command runs.

```bash
# Fix git-changed files only (fast, safe for pre-commit)
composer pint:fix

# Fix a specific directory
composer pint:fix -- app/Http

# Fix everything
composer pint:fix:all

# Check formatting without changing anything (CI-friendly)
composer pint:check

# Check only a path
composer pint:check -- app/Models

# Repair files that couldn't be auto-fixed
composer pint:repair

# PHPStan at default level (256 MB memory limit)
composer phpstan:analyse

# Stricter level
composer phpstan:analyse -- --level=8

# Analyse a single directory
composer phpstan:analyse -- app/Services

# Custom PHPStan config
composer phpstan:analyse -- -c phpstan-strict.neon

# Apply PHPStan's auto-fixable errors (experimental)
composer phpstan:fix

# Raise the memory limit (flag, or PHPSTAN_MEMORY_LIMIT env var; default 256M)
composer phpstan:analyse -- --memory-limit=1G

# Pint check + PHPStan in one shot (full CI quality gate)
composer qa

# SonarQube scan
composer sonar

# SonarQube on a feature branch
composer sonar -- -Dsonar.branch.name=feat/my-feature
```

---

### Dependency Analysis (`Masgeek\ComposerScripts\Deps`)

Requires [`icanhazstring/composer-unused`](https://github.com/icanhazstring/composer-unused).

```bash
# List packages that are required but not referenced in code
composer check-deps
```

---

### Rector, PHP compatibility & git hooks

Each tool is only required when its command runs: [`rector/rector`](https://getrector.com),
[`phpstan/phpstan`](https://phpstan.org), and `squizlabs/php_codesniffer` + `phpcompatibility/php-compatibility`.

```bash
# Snapshot today's PHPStan errors into a baseline so only NEW errors fail CI
composer phpstan:baseline

# Analyse only PHP files changed vs HEAD (plus untracked files) — fast feedback
composer phpstan:diff

# ...or changed vs a branch, at a stricter level
composer phpstan:diff -- --base=origin/develop --level=8

# Preview Rector changes without touching files (CI-friendly)
composer rector:check

# Apply Rector changes (optionally to a path)
composer rector:fix
composer rector:fix -- src

# Check code against a PHP version range (default 8.2-)
composer php:compat
PHP_COMPAT_VERSION=8.4- composer php:compat -- src

# Install a git pre-commit hook running pint:check + phpstan:diff
# (never overwrites a hook it did not create)
composer hooks:install
```

---

### CI & dependency audit

Chained scripts — they just run other scripts in order and stop at the first failure.

```bash
# Full pipeline: qa → test:ci → audit
composer ci

# Outdated direct dependencies, then known security advisories
composer audit

# Why can't package X be installed / upgraded?
composer deps:why -- vendor/package 2.0
```

---

### Named-arguments fixer commands

Rewrites positional arguments to named ones for PHPStan `namedArguments.required` errors.
Needs the PHPStan rule and `namedArgs` error formatter described in the
[full guide](docs/named-args-fixer.md).

```bash
# Preview what would change (nothing is written)
composer fix:named-args -- --dry-run

# Apply fixes, limited to a path
composer fix:named-args -- src/Services

# Fix named args, then let PHPStan apply its own auto-fixes
composer fix:all
```

Ambiguous calls are reported, never guessed. Every rewritten file is validated with `php -l`
(skip with `--no-lint`). Run `composer fix:named-args -- --help` for all options.

---

## Extending the package

Compose package callbacks with project-specific steps in any `scripts` array:

```json
{
    "scripts": {
        "verify": [
            "Masgeek\\ComposerScripts\\CodeQuality::pintCheck",
            "Masgeek\\ComposerScripts\\CodeQuality::analyse",
            "Masgeek\\ComposerScripts\\Testing::ci",
            "Masgeek\\ComposerScripts\\CodeQuality::sonar"
        ],
        "fresh": [
            "@php bin/migrate-fresh.php"
        ]
    }
}
```

---

## Requirements

- PHP **8.2 – 8.5** (CI matrix; PHPUnit 11 on 8.2, 12 on 8.3, 13 on 8.4+)
- Composer **2.x**

Framework-agnostic — works with Laravel, Symfony, or plain PHP projects. Laravel/artisan commands live in
[masgeek/artisan-toolkit](https://github.com/masgeek/artisan-toolkit).
Each script only requires its own tool (`pest`, `pint`, `phpstan`, `sonar-scanner`, etc.)
and only when that specific script is run.

## Environment variables

| Variable | Used by | Default |
|---|---|---|
| `DEV_PORT` | `dev` | `8000` |
| `PHPSTAN_MEMORY_LIMIT` | `phpstan:*`, `fix:named-args`, `fix:all` | `256M` for `phpstan:analyse`, `1G` for the fixer |
| `PHP_COMPAT_VERSION` | `php:compat` | `8.2-` |

---

## Named-arguments fixer

Rewrites positional arguments to named ones for PHPStan `namedArguments.required` errors
(raised by your project's own `EnforceNamedArgumentsRule`). Parameter names come from PHPStan itself, so
framework, facade and internal calls resolve correctly. Nothing else in a file changes (formatting,
comments and line endings are preserved), and every rewritten file is re-parsed and `php -l` checked before
it is written. Calls that cannot be resolved safely are **reported, never guessed**: spread arguments,
variadic parameters, first-class callables, dynamic callees, unknown classes and ambiguous callees.

### Setup (required once per project)

The fixer needs two things in your `phpstan.neon`: the `namedArgs` error formatter, and a rule that attaches
metadata to its errors.

```neon
services:
    # 1. The error formatter — without it PHPStan fails with:
    #    Error formatter "namedArgs" not found
    errorFormatter.namedArgs:
        class: Masgeek\ComposerScripts\NamedArgs\ErrorFormatter

    # 2. Your rule, constructed with a ReflectionProvider so it can emit metadata
    -
        class: App\PHPStan\Rules\EnforceNamedArgumentsRule
        arguments:
            minimumArgCount: 2
            allowedFunctions: []
            reflectionProvider: @PHPStan\Reflection\ReflectionProvider
        tags:
            - phpstan.rules.rule
```

If `phpstan.neon` already has a `services:` block, add the entries under it rather than declaring a second one.
The rule must call `ParameterResolver::metadata()`; see the
[full guide](docs/named-args-fixer.md#wiring-it-into-a-project) for the rule changes.

Without rule metadata only PHP built-in functions are resolved (via reflection); everything else is reported.

### Usage

```bash
composer fix:named-args -- --dry-run            # report only, write nothing
composer fix:named-args                         # fix everything
composer fix:named-args -- --path=app/Http      # limit to a path (repeatable)
composer fix:all                                # fixer, then `phpstan analyse --fix`

# Reuse a saved report instead of re-running PHPStan
php vendor/bin/phpstan analyse --error-format=namedArgs > report.json
composer fix:named-args -- --json=report.json
```

| Option | Purpose |
|---|---|
| `--project=DIR` | Project root (default: current directory) |
| `--json=FILE\|-` | Read a saved report from a file or stdin instead of running PHPStan |
| `--phpstan=BIN` | PHPStan binary (default: `vendor/bin/phpstan`) |
| `--config=FILE` | PHPStan config file, passed as `-c` |
| `--memory-limit=N` | PHPStan memory limit (default: `$PHPSTAN_MEMORY_LIMIT` or `1G`) |
| `--format=NAME` | Error formatter that emits metadata (default: `namedArgs`) |
| `--path=PATH` | Only fix files under this path |
| `--dry-run` | Report what would change without writing |
| `--no-lint` | Skip the `php -l` check on rewritten files |

**Exit codes:** `0` nothing left to do, `1` some calls were skipped or failed lint, `2` usage or runtime error.
For `fix:all`, extra arguments go to the fixer only; if the fixer leaves calls for manual review,
`phpstan:fix` still runs and the script fails at the end so the leftovers are not missed.

### Troubleshooting

| Message | Cause and fix |
|---|---|
| `Error formatter "namedArgs" not found` / `PHPStan produced no JSON` | The formatter is not registered. Add the `errorFormatter.namedArgs` service shown in [Setup](#setup-required-once-per-project). |
| `no parameter metadata available` | The rule is not emitting metadata. Update it to call `ParameterResolver::metadata()` and re-run PHPStan (clear its result cache if needed). |
| `cannot prove the call targets the global function` | No metadata and the call could be shadowed (namespaced file, local definition or `use function`). Fix the rule wiring above. |
| `call not found at the reported position` | The report is stale — the file changed after PHPStan ran. Re-run the fixer without `--json`. |
| `cannot read PHPStan JSON from …` | The `--json` file is missing or empty. |

Full guide: [docs/named-args-fixer.md](docs/named-args-fixer.md).

---

## Development

```bash
composer install
composer test                       # PHPUnit, no coverage
composer test -- --filter=NAME      # a single test or class
composer test:coverage              # needs Xdebug or PCOV
```

### Trying your changes in a real project (local symlink)

Point the consuming project at your local checkout with a Composer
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

`url` is the absolute path to your local checkout of this package (adjust it to where you cloned it; use forward
slashes on Windows, and `/home/you/composer-scripts`-style paths elsewhere). Then install it:

```bash
composer update masgeek/composer-scripts
```

Verify the link:

```bash
composer show masgeek/composer-scripts    # "source" should show the local path
composer scripts                          # the plugin's scripts should be listed
```

Notes:

- `composer.json` changes in this package (for example `require` or `autoload`) are only picked up after
  re-running `composer update masgeek/composer-scripts`; PHP changes under `src/` apply instantly.
- On Windows, creating symlinks needs Developer Mode or an elevated shell. If Composer cannot symlink it falls
  back to copying the files, and you must re-run `composer update masgeek/composer-scripts` after every change.
- To switch back to the released version, remove the `repositories` entry and run
  `composer update masgeek/composer-scripts`.
- Do not commit the `path` repository to the consuming project.

### Adding scripts

Adding or renaming a script means updating three places together: `Plugin::DEFAULT_SCRIPTS`
(`src/Plugin.php`), [`scripts.json`](scripts.json), and the table in
[All available scripts](#all-available-scripts).
