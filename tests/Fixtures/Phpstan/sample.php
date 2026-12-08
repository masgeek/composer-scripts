<?php

namespace Sample;

class Mailer
{
    public function send(string $to, string $body): void {}

    public static function make(int $first, int $second): int
    {
        return $first + $second;
    }
}

function run(Mailer $mailer): void
{
    $mailer->send('a@example.com', 'hello');
    Mailer::make(1, 2);
    $hash = hash('sha256', 'data');
    $mailer?->send('b@example.com', 'again');
}
