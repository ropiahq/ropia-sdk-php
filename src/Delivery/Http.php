<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;

/**
 * How this SDK reaches Ropia. Every request has a stated end: one that hung
 * would hold a web request open behind it.
 */
interface Http
{
    /**
     * Fetches an address.
     *
     * @param array<string, string> $headers Sent as given.
     * @param int $timeoutMs How long the whole request may take, start to finish.
     * @return Reply Whatever its status; the caller decides what a status means.
     * @throws RopiaError With code `NETWORK` if the request could not be completed at all.
     */
    public function get(string $url, array $headers, int $timeoutMs): Reply;

    /**
     * Sends a body to an address.
     *
     * @param array<string, string> $headers Sent as given.
     * @param string $body Sent as given; the caller sets its content type.
     * @throws RopiaError With code `NETWORK` if the request could not be completed.
     */
    public function post(string $url, array $headers, string $body, int $timeoutMs): Reply;

    /**
     * Opens a stream and leaves it open.
     *
     * @param array<string, string> $headers Sent as given.
     * @param int $connectTimeoutMs How long to wait for Ropia to answer at all.
     * The stream itself has no limit: it is meant to stay open, and the caller
     * watches for silence instead.
     */
    public function stream(string $url, array $headers, int $connectTimeoutMs): EventStream;
}
