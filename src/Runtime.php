<?php

declare(strict_types=1);

namespace Ropia;

/**
 * Whether this PHP can hold a connection open.
 *
 * Under PHP-FPM, and every other web server interface, the process ends when
 * the request does, so there is nothing for a stream to be held by. A command,
 * a worker and FrankenPHP in worker mode all live long enough.
 */
final class Runtime
{
    /** The server interfaces whose processes outlive one request. */
    private const LONG_LIVED = ['cli', 'phpdbg', 'embed', 'frankenphp'];

    /** @param string $sapi Which server interface to judge. Defaults to the one running. */
    public static function canHoldAStream(string $sapi = PHP_SAPI): bool
    {
        return in_array($sapi, self::LONG_LIVED, true);
    }

    /**
     * What to tell an application that asked for streaming where it cannot
     * work. It names the way to get the same freshness, because the answer is
     * never "accept slower updates".
     */
    public static function whyNoStream(string $sapi = PHP_SAPI): string
    {
        return 'This PHP cannot hold a stream open: it runs as ' . $sapi
            . ', which ends the process when the request ends. Either set updates to "poll", '
            . 'or run the bin/ropia-sync command alongside this application: it holds the stream '
            . 'and keeps the shared ruleset current, so your requests see a change just as quickly.';
    }
}
