<?php

namespace Masgeek\ComposerScripts\NamedArgs;

use InvalidArgumentException;

/**
 * Extracts `namedArguments.required` errors from PHPStan JSON output.
 */
final class PhpstanReport
{
    public const IDENTIFIER = 'namedArguments.required';

    /**
     * @return array<string, list<Target>> Targets grouped by file path.
     */
    public static function parse(string $json): array
    {
        $start = strpos($json, '{');
        $data = $start === false ? null : json_decode(substr($json, $start), true);

        if (!is_array($data) || !isset($data['files']) || !is_array($data['files'])) {
            throw new InvalidArgumentException('Input is not PHPStan JSON output.');
        }

        $errors = array_filter((array) ($data['errors'] ?? []), 'is_string');

        if ($errors !== []) {
            throw new InvalidArgumentException('PHPStan reported analysis errors, so the report is incomplete: ' . implode('; ', $errors));
        }

        $grouped = [];

        foreach ($data['files'] as $file => $info) {
            foreach ($info['messages'] ?? [] as $message) {
                if (($message['identifier'] ?? null) !== self::IDENTIFIER) {
                    continue;
                }

                $text = (string) ($message['message'] ?? '');
                $meta = is_array($message['metadata'] ?? null) ? $message['metadata'] : [];
                $params = isset($meta['params']) && is_array($meta['params']) ? array_values($meta['params']) : null;

                $callee = isset($meta['callee']) ? (string) $meta['callee'] : null;
                if ($callee === null && preg_match('/^Call to (.+?) passes /', $text, $m) === 1) {
                    $callee = $m[1];
                }

                $grouped[(string) $file][] = new Target(
                    file: (string) $file,
                    line: (int) ($message['line'] ?? 0),
                    message: $text,
                    params: $params,
                    reason: isset($meta['reason']) ? (string) $meta['reason'] : null,
                    start: isset($meta['start']) ? (int) $meta['start'] : null,
                    end: isset($meta['end']) ? (int) $meta['end'] : null,
                    nodeClass: isset($meta['nodeClass']) ? (string) $meta['nodeClass'] : null,
                    callee: $callee,
                );
            }
        }

        return $grouped;
    }
}
