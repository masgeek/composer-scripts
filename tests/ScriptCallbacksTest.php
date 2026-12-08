<?php

namespace Masgeek\ComposerScripts\Tests;

use Masgeek\ComposerScripts\CodeQuality;
use Masgeek\ComposerScripts\Deps;
use Masgeek\ComposerScripts\DevServer;
use Masgeek\ComposerScripts\Testing;

class ScriptCallbacksTest extends TestCase
{
    public function testCodeQualityCommandsBuildExpectedInvocations(): void
    {
        $project = $this->createTempDir();
        $vendorBin = $project . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin';
        $log = $project . DIRECTORY_SEPARATOR . 'quality.log';

        $this->createLoggingBatch($vendorBin . DIRECTORY_SEPARATOR . $this->scriptName('pint'), $log);
        $this->createLoggingBatch($vendorBin . DIRECTORY_SEPARATOR . $this->scriptName('phpstan'), $log);

        $event = $this->createEvent(
            $project . DIRECTORY_SEPARATOR . 'vendor',
            ['app/Http', '--preset=psr12'],
            $this->createIoCollector(),
        );

        CodeQuality::pintFix($event);
        CodeQuality::pintFixAll($event);
        CodeQuality::pintCheck($event);
        CodeQuality::pintRepair($event);
        CodeQuality::analyse($event);
        CodeQuality::check($event);

        self::assertSame([
            '--dirty app/Http --preset=psr12',
            'app/Http --preset=psr12',
            '--test app/Http --preset=psr12',
            '--repair app/Http --preset=psr12',
            'analyse --memory-limit=256M app/Http --preset=psr12',
            'analyse --memory-limit=256M app/Http --preset=psr12',
        ], $this->readLogLines($log));
    }

    public function testCodeQualityAllRunsPintCheckThenPhpstan(): void
    {
        $project = $this->createTempDir();
        $vendorBin = $project . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin';
        $log = $project . DIRECTORY_SEPARATOR . 'quality-all.log';

        $this->createLoggingBatch($vendorBin . DIRECTORY_SEPARATOR . $this->scriptName('pint'), $log);
        $this->createLoggingBatch($vendorBin . DIRECTORY_SEPARATOR . $this->scriptName('phpstan'), $log);

        $event = $this->createEvent($project . DIRECTORY_SEPARATOR . 'vendor', io: $this->createIoCollector());

        CodeQuality::all($event);

        self::assertSame([
            '--test',
            'analyse --memory-limit=256M',
        ], $this->readLogLines($log));
    }

    public function testDepsChecksUnusedDependencies(): void
    {
        $project = $this->createTempDir();
        $vendorBin = $project . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin';
        $log = $project . DIRECTORY_SEPARATOR . 'deps.log';

        $this->createLoggingBatch($vendorBin . DIRECTORY_SEPARATOR . $this->scriptName('composer-unused'), $log);

        Deps::checkUnused($this->createEvent($project . DIRECTORY_SEPARATOR . 'vendor', io: $this->createIoCollector()));

        self::assertSame([''], $this->readLogLines($log));
    }

    public function testTestingCommandsBuildExpectedPestInvocations(): void
    {
        $project = $this->createTempDir();
        $vendorBin = $project . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin';
        $log = $project . DIRECTORY_SEPARATOR . 'testing.log';
        $errors = [];

        $this->createLoggingBatch($vendorBin . DIRECTORY_SEPARATOR . $this->scriptName('pest'), $log);
        chdir($project);

        $event = $this->createEvent(
            $project . DIRECTORY_SEPARATOR . 'vendor',
            ['--filter=CheckoutTest'],
            $this->createIoCollector(errors: $errors),
        );

        Testing::run($event);
        Testing::unit($event);
        Testing::feature($event);
        Testing::controllers($event);
        Testing::services($event);
        Testing::retry($event);
        Testing::dirty($event);
        Testing::ci($event);
        Testing::file($event);
        Testing::coverage($event);
        Testing::coverageXml($event);

        self::assertSame([], $errors);
        self::assertSame([
            '--bail --filter=CheckoutTest',
            'tests/Unit --filter=CheckoutTest',
            'tests/Feature --filter=CheckoutTest',
            'tests/Feature/Http/Controllers --filter=CheckoutTest',
            'tests/Unit/Services --filter=CheckoutTest',
            '--retry --bail --filter=CheckoutTest',
            '--dirty --filter=CheckoutTest',
            '--filter=CheckoutTest',
            '--filter=CheckoutTest',
            '--coverage --filter=CheckoutTest',
            '--coverage-clover=storage/coverage/coverage.xml --filter=CheckoutTest',
        ], $this->readLogLines($log));
    }

    public function testDevServerServeStartsPhpBuiltInServer(): void
    {
        $project = $this->createTempDir();
        $binDir = $project . DIRECTORY_SEPARATOR . 'bin';
        $log = $project . DIRECTORY_SEPARATOR . 'serve.log';

        $this->createLoggingBatch($binDir . DIRECTORY_SEPARATOR . $this->scriptName('php'), $log);
        $this->prependPath($binDir);
        putenv('DEV_PORT=9010');
        chdir($project);

        $event = $this->createEvent(
            $project . DIRECTORY_SEPARATOR . 'vendor',
            ['--host=0.0.0.0'],
            $this->createIoCollector(),
        );

        DevServer::serve($event);

        self::assertSame(['-S localhost:9010 -t public --host=0.0.0.0'], $this->readLogLines($log));
    }

}
