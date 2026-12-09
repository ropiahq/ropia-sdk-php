<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

/**
 * Getting what the pool is holding to Ropia, and knowing when not to try.
 *
 * Every batch is written down before any of it goes out, so a worker stopped
 * mid-request leaves the next one what it was carrying. A batch Ropia may yet
 * take stays where it is under the id it already has, and nothing else goes
 * out until the wait Ropia asked for is over.
 */
final class Sending
{
    /**
     * How long to wait before offering a report again when Ropia did not ask
     * for a delay. Nothing: a send whose answer was lost is not Ropia asking
     * this runtime to slow down, and the report is owed. A delay Ropia did
     * ask for is honoured instead, and by every worker sharing the pool.
     */
    private const RETRY_AFTER_MS = 0;

    /** The first report comes early, so a new integration shows in the console within a minute or so. */
    private const FIRST_REPORT_MS = 60_000;

    private const REPORT_EVERY_MS = 5 * 60_000;

    public function __construct(
        private readonly Sender $sender,
        private readonly PooledCounts $pooled,
    ) {
    }

    /**
     * Sends whatever the pool is holding that is due.
     *
     * @param float $now Milliseconds since the epoch.
     * @return bool Whether counting may continue. False only when Ropia
     * refused the credential, which no retry will fix.
     */
    public function whatIsReady(float $now): bool
    {
        $this->pooled->readyForSending($now, static fn (Counts $counts): array => Batch::of($counts, $now, $counts->version));

        // A delay Ropia asked for is about this runtime, not one report.
        // The counting has already happened; only sending waits.
        if ($now < $this->pooled->sendingHeldUntil()) {
            return true;
        }

        foreach ($this->pooled->outstandingDue($now) as $batch) {
            $outcome = $this->sender->send($batch);
            if ($outcome === Sender::REFUSED) {
                $this->pooled->dropOutstanding((string) ($batch['batchId'] ?? ''));

                return false;
            }
            if ($outcome === Sender::ACCEPTED) {
                $this->pooled->dropOutstanding((string) ($batch['batchId'] ?? ''));
                continue;
            }
            $wait = $this->sender->lastRetryAfterMs() ?? self::RETRY_AFTER_MS;
            if ($wait > 0) {
                $this->pooled->holdSendingUntil($now + $wait);
            }

            return true;
        }

        return true;
    }

    /**
     * Whether the pool has been counting for long enough to report.
     *
     * @param float $now Milliseconds since the epoch.
     */
    public function isDue(float $now): bool
    {
        $since = $this->pooled->since();
        if ($since === null) {
            return false;
        }
        $waited = $now - $since;

        return $waited >= self::FIRST_REPORT_MS && $waited >= min(self::REPORT_EVERY_MS, Window::LONGEST_MS);
    }
}
