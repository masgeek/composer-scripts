<?php

namespace Masgeek\ComposerScripts;

use Composer\Composer;
use Composer\IO\IOInterface;
use Composer\Plugin\PluginInterface;

/**
 * Composer plugin that auto-injects script callbacks into the root package.
 *
 * When this package is installed, all default scripts are available immediately
 * without any manual entries in the consumer's composer.json.
 *
 * Scripts already defined in the consumer's composer.json are never overwritten,
 * so individual overrides always win.
 *
 * Consumer only needs one line in their config:
 *
 *   "allow-plugins": { "masgeek/composer-scripts": true }
 */
class Plugin implements PluginInterface
{
    /**
     * Default scripts injected into any project that requires this package.
     * Keys map to composer script names; values are the class-method callbacks.
     */
    private const DEFAULT_SCRIPTS = [
        // ---- Testing (Pest) -------------------------------------------------
        'test'               => ['Masgeek\\ComposerScripts\\Testing::run'],
        'test:unit'          => ['Masgeek\\ComposerScripts\\Testing::unit'],
        'test:feature'       => ['Masgeek\\ComposerScripts\\Testing::feature'],
        'test:controllers'   => ['Masgeek\\ComposerScripts\\Testing::controllers'],
        'test:services'      => ['Masgeek\\ComposerScripts\\Testing::services'],
        'test:retry'         => ['Masgeek\\ComposerScripts\\Testing::retry'],
        'test:dirty'         => ['Masgeek\\ComposerScripts\\Testing::dirty'],
        'test:ci'            => ['Masgeek\\ComposerScripts\\Testing::ci'],
        // bare pest — for IDE file-level runners; also aliased as pest:test
        'test:file'          => ['Masgeek\\ComposerScripts\\Testing::file'],
        'pest:test'          => ['Masgeek\\ComposerScripts\\Testing::file'],
        // coverage
        'pest:coverage'      => ['Masgeek\\ComposerScripts\\Testing::coverage'],
        'pest:coverage:xml'  => ['Masgeek\\ComposerScripts\\Testing::coverageXml'],
        'pest:coverage-xml'  => ['Masgeek\\ComposerScripts\\Testing::coverageXml'],

        // ---- Code quality ---------------------------------------------------
        // Pint (code style)
        'pint:fix'           => ['Masgeek\\ComposerScripts\\CodeQuality::pintFix'],
        'pint:fix:all'       => ['Masgeek\\ComposerScripts\\CodeQuality::pintFixAll'],
        'pint:check'         => ['Masgeek\\ComposerScripts\\CodeQuality::pintCheck'],
        'pint:repair'        => ['Masgeek\\ComposerScripts\\CodeQuality::pintRepair'],
        // PHPStan (static analysis)
        // qa = pint:check + phpstan:analyse
        'phpstan:analyse'   => ['Masgeek\\ComposerScripts\\CodeQuality::analyse'],
        'phpstan:fix'       => ['Masgeek\\ComposerScripts\\CodeQuality::analyseFix'],
        'qa'                => ['Masgeek\\ComposerScripts\\CodeQuality::all'],
        'phpstan:baseline'   => ['Masgeek\\ComposerScripts\\CodeQuality::baseline'],
        'phpstan:diff'       => ['Masgeek\\ComposerScripts\\CodeQuality::diff'],
        'rector:fix'         => ['Masgeek\\ComposerScripts\\CodeQuality::rectorFix'],
        'rector:check'       => ['Masgeek\\ComposerScripts\\CodeQuality::rectorCheck'],
        'php:compat'         => ['Masgeek\\ComposerScripts\\CodeQuality::phpCompat'],
        // full gate: style + static analysis, tests, dependency audit
        'ci'                 => ['@qa', '@test:ci', '@audit'],
        // sonar
        'sonar'              => ['Masgeek\\ComposerScripts\\CodeQuality::sonar'],

        // ---- Dev server -----------------------------------------------------
        'dev'                => ['Masgeek\\ComposerScripts\\DevServer::serve'],

        // ---- Dependencies ---------------------------------------------------
        // outdated direct deps first so extra args reach `composer audit`
        'audit'              => ['@composer outdated --direct', '@composer audit'],
        'deps:why'           => ['@composer why-not'],
        'hooks:install'      => ['Masgeek\\ComposerScripts\\Hooks::install'],
        'check-deps'         => ['Masgeek\\ComposerScripts\\Deps::checkUnused'],

        // ---- Refactoring ----------------------------------------------------
        'fix:named-args'     => ['Masgeek\\ComposerScripts\\NamedArgs::fix'],

        'fix:all'            => ['Masgeek\\ComposerScripts\\NamedArgs::all'],

        // ---- Meta -----------------------------------------------------------
        // Shorthand for `composer run-script --list`
        'scripts'            => ['@composer run-script --list'],

    ];

    public function activate(Composer $composer, IOInterface $io): void
    {
        $package  = $composer->getPackage();
        $existing = $package->getScripts();

        $injected = 0;

        foreach (self::DEFAULT_SCRIPTS as $name => $callbacks) {
            if (!array_key_exists($name, $existing)) {
                $existing[$name] = $callbacks;
                $injected++;
            }
        }

        if ($injected > 0) {
            $package->setScripts($existing);
        }
    }

    public function deactivate(Composer $composer, IOInterface $io): void {}

    public function uninstall(Composer $composer, IOInterface $io): void {}
}
