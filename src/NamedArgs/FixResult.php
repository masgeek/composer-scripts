<?php

namespace Masgeek\ComposerScripts\NamedArgs;

final class FixResult
{
    /**
     * @param  list<Target>  $fixed
     * @param  list<array{target: Target, reason: string}>  $skipped
     */
    public function __construct(
        public readonly string $source,
        public readonly array $fixed,
        public readonly array $skipped,
    ) {}

    public function changed(): bool
    {
        return $this->fixed !== [];
    }
}
