<?php

namespace Masgeek\ComposerScripts\NamedArgs;

/**
 * One `namedArguments.required` error, optionally carrying PHPStan-resolved metadata.
 */
final class Target
{
    /**
     * @param  list<string>|null  $params  Parameter names for each positional argument, if resolved.
     */
    public function __construct(
        public readonly string $file,
        public readonly int $line,
        public readonly string $message,
        public readonly ?array $params = null,
        public readonly ?string $reason = null,
        public readonly ?int $start = null,
        public readonly ?int $end = null,
        public readonly ?string $nodeClass = null,
        public readonly ?string $callee = null,
    ) {}
}
