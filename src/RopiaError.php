<?php

declare(strict_types=1);

namespace Ropia;

use RuntimeException;
use Throwable;

/**
 * What went wrong reaching Ropia, as an error the application can read.
 *
 * Evaluation never raises one of these, because an application must keep
 * serving whether or not Ropia is reachable. They reach you through
 * `$ropia->status()->lastError`, which is cleared by the next contact that
 * succeeds.
 */
final class RopiaError extends RuntimeException
{
    private readonly string $ropiaCode;

    /**
     * @param string $code Ropia's own error code, or one of `NETWORK`,
     * `STREAM_IDLE`, `STREAM_CLOSED`, `PROTOCOL`, `RULESET_REJECTED`,
     * `DOWNLOAD_FAILED` or `CREDENTIAL_REVOKED`.
     * @param string $message What happened, in words an operator can act on.
     * @param int|null $status The HTTP status Ropia answered with, when the
     * error came from a reply.
     * @param bool $fatal True when retrying cannot succeed until the
     * credential or an option changes.
     * @param int|null $retryAfterMs How long Ropia asked this process to wait.
     */
    public function __construct(
        string $code,
        string $message,
        public readonly ?int $status = null,
        public readonly bool $fatal = false,
        public readonly ?int $retryAfterMs = null,
        ?Throwable $cause = null,
    ) {
        parent::__construct($message, 0, $cause);
        $this->ropiaCode = $code;
    }

    /**
     * Ropia's error code. PHP's own `getCode()` is not used: it is an integer,
     * and these codes are words.
     */
    public function code(): string
    {
        return $this->ropiaCode;
    }
}
