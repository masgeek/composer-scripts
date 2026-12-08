# Changelog

All notable changes to this project are documented in this file.

## [Unreleased]

_No notable changes._

## [1.0.0] - 2026-12-08

### ⚠️ BREAKING CHANGES

- **scripts:** make composer-scripts framework-agnostic and add ci, audit, rector, phpstan:diff — all Laravel/artisan scripts are removed with no aliases.
- **scripts:** replace lint:* with phpstan:* and qa — the lint:* scripts are removed with no aliases.

### ✨ Features

- add Dependabot configuration and release PR template (d4d0362)
- **scripts:** make composer-scripts framework-agnostic and add ci, audit, rector, phpstan:diff (5fec16c)
- **named-args:** add named-arguments fixer scripts and documentation (b46c7e8)
- **scripts:** replace lint:* with phpstan:* and qa (8ce9ec3)
- **lint:** make phpstan memory limit configurable (b0ded3a)
- **lint:** add fix:all chaining named-args fix and phpstan --fix (ec87ffe)
- **lint:** add lint:analyse-fix script for phpstan --fix (18357af)
- **named-args:** add PHPStan-driven fixer for namedArguments.required (8f78dbf)

### 🐛 Bug fixes

- **fixer:** compare namespace/class qualifiers when validating a report's callee (e98a9ef)
- address review feedback on named-args fixer, phpstan:diff, php:compat and hooks (8099b86)
- update coverage scripts to generate clover report and add coverage badge command (088d980)
- update test:coverage script to use environment variable for coverage (55d496d)
- **composer:** reorganize composer.json structure for clarity (5eaaae4)
- **testing:** standardize indentation in `Testing` class methods (bf211eb)

## [0.0.2] - 2026-07-15

### 🐛 Bug fixes

- **tests:** improve clarity in multi-word argument re-wrapping comment (cd58c58)

## [0.0.1] - 2026-05-25

### ✨ Features

- **composer:** add PHPUnit coverage script (a6ba367)
- **testing:** add PHPUnit configuration file (2d08f6a)
- **ci:** add GitHub workflows for automation (1c3e1c7)
- **composer-support:** add reusable Composer script classes for automation (6ae612c)
- **composer-support:** add support for running artisan commands via Composer scripts (f19de70)
- **composer:** add predefined scripts.json for project automation (e13967b)
- **composer:** add initial composer.json configuration file (dcb1a93)

### 🐛 Bug fixes

- **tests:** resolve line ending and interpolation issues in `createLoggingBatch` (ec40de3)
- **tests:** remove unused color options in `ScriptCallbacksTest` assertion (204cdd7)
- **tests:** resolve deprecation warnings from PHP 8.2+ string interpolation (e322e9f)
- **dev-server:** remove hardcoded colors in concurrent processes (965ad5e)
- **tests:** correct string formatting in command assertion (712015c)
- **dev-server:** correct string syntax for process names in command array (2b7b6cf)
- **ci:** trigger next-release workflow only after successful unit tests (ab02d91)
- **ci:** remove deprecated composer flag in unit-test workflow (908132e)
- **composer-support:** correct argument handling in Testing and DevServer (8647e75)

### ♻️ Refactoring

- **testing:** use `scriptName` helper for dynamic script resolution in callbacks (b0bbbaf)
- **testing:** improve cross-platform batch script handling in `TestCase` (fd6569d)
- **testing:** use `scriptName` helper for batch script resolution (0a5e920)
- **testing:** centralize artisan script resolution in tests (bb1ded6)
- **testing:** centralize Pest invocation logic into `pestRun` helper (7363241)

### 📝 Documentation

- add comprehensive README file detailing usage and features (c8e6830)

### Other changes

- `fix(tests): improve argument handling in createLoggingBatch for Windows and POSIX` (0248968)
