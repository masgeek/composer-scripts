<?php

namespace Masgeek\ComposerScripts;

use Composer\Config;
use Composer\Script\Event;
use Masgeek\ComposerScripts\Support\Runner;

/**
 * Composer script callback for local development.
 *
 * Calls Config::disableProcessTimeout() so Composer never kills the server
 * after the default 300-second limit.
 *
 * Usage in composer.json:
 *
 *   "dev": "Masgeek\\ComposerScripts\\DevServer::serve",
 */
class DevServer
{
    /** Start the built-in PHP dev server on DEV_PORT (default 8000), docroot `public`. */
    public static function serve(Event $event): void
    {
        Config::disableProcessTimeout();

        $port = (int) (getenv('DEV_PORT') ?: 8000);

        Runner::run($event, ["php -S localhost:{$port} -t public" . Runner::args($event)]);
    }
}
