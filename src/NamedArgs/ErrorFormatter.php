<?php

namespace Masgeek\ComposerScripts\NamedArgs;

use PHPStan\Command\AnalysisResult;
use PHPStan\Command\ErrorFormatter\ErrorFormatter as PhpstanErrorFormatter;
use PHPStan\Command\Output;

/**
 * PHPStan's built-in JSON formatter drops error metadata. This one emits the same
 * structure plus a `metadata` key per message, which the fixer consumes.
 *
 * Register in phpstan.neon:
 *
 *   services:
 *       errorFormatter.namedArgs:
 *           class: Masgeek\ComposerScripts\NamedArgs\ErrorFormatter
 *
 * and run: phpstan analyse --error-format=namedArgs
 */
final class ErrorFormatter implements PhpstanErrorFormatter
{
    public function formatErrors(AnalysisResult $analysisResult, Output $output): int
    {
        $files = [];

        foreach ($analysisResult->getFileSpecificErrors() as $error) {
            $path = $error->getFilePath();
            $files[$path] ??= ['errors' => 0, 'messages' => []];
            $files[$path]['errors']++;

            $message = [
                'message' => $error->getMessage(),
                'line' => $error->getLine(),
                'ignorable' => $error->canBeIgnored(),
            ];

            if ($error->getIdentifier() !== null) {
                $message['identifier'] = $error->getIdentifier();
            }
            if ($error->getTip() !== null) {
                $message['tip'] = $error->getTip();
            }
            if ($error->getMetadata() !== []) {
                $message['metadata'] = $error->getMetadata();
            }

            $files[$path]['messages'][] = $message;
        }

        $payload = [
            'totals' => [
                'errors' => count($analysisResult->getNotFileSpecificErrors()),
                'file_errors' => count($analysisResult->getFileSpecificErrors()),
            ],
            'files' => (object) $files,
            'errors' => $analysisResult->getNotFileSpecificErrors(),
        ];

        $output->writeRaw(json_encode($payload, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return $analysisResult->hasErrors() ? 1 : 0;
    }
}
