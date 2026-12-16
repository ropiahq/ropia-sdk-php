<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;

/**
 * Which worker sharing a directory goes and refreshes the ruleset.
 *
 * One at a time, and not again until the quiet period written in the file has
 * passed. The lock is one the operating system releases on its own, so a
 * process killed mid-refresh does not leave every other one waiting for ever,
 * and the moment written in the file is what makes a Ropia that is down cost
 * one slow request rather than all of them.
 */
final class RefreshClaim
{
    /** @var resource|null The lock held while this process refreshes. */
    private $held = null;

    /** The moment written when the claim was taken, to write again beside a reason. */
    private float $until = 0.0;

    /** Why the refresh this process was turned away from had failed. */
    private ?RopiaError $because = null;

    public function __construct(private readonly string $path)
    {
    }

    /** Whether this process is the one to refresh now. */
    public function take(int $quietSeconds): bool
    {
        $file = @fopen($this->path, 'c+');
        if ($file === false) {
            // Better to refresh twice than never.
            return true;
        }
        if (!flock($file, LOCK_EX | LOCK_NB)) {
            fclose($file);

            return false;
        }
        $written = (string) stream_get_contents($file);
        if (microtime(true) < (float) $written) {
            // Whoever wrote the moment may have left the reason beside it, so
            // this process can say why without having asked Ropia itself.
            $this->because = self::reasonIn($written);
            flock($file, LOCK_UN);
            fclose($file);

            return false;
        }
        $this->because = null;
        $this->held = $file;
        $this->until = microtime(true) + $quietSeconds;
        $this->waitUntil($this->until);

        return true;
    }

    /** Clears the quiet period and lets the next worker through. */
    public function succeeded(): void
    {
        $this->waitUntil(0.0);
        $this->release();
    }

    /**
     * The moment written when the claim was taken stands, so the next attempt
     * waits, and the reason goes beside it for whoever that is.
     *
     * @param RopiaError|null $failure What went wrong, where it is known.
     */
    public function failed(?RopiaError $failure = null): void
    {
        if ($failure !== null) {
            $this->waitUntil($this->until, $failure);
        }
        $this->release();
    }

    /** Why the refresh this process was last turned away from had failed. */
    public function turnedAwayBecause(): ?RopiaError
    {
        return $this->because;
    }

    /** Reads a reason written beside a moment, if one is there and still makes sense. */
    private static function reasonIn(string $written): ?RopiaError
    {
        $break = strpos($written, "\n");
        if ($break === false) {
            return null;
        }
        $said = json_decode(substr($written, $break + 1), true);
        if (!is_array($said) || !is_string($said['code'] ?? null) || !is_string($said['message'] ?? null)) {
            return null;
        }

        return new RopiaError(
            $said['code'],
            $said['message'],
            is_int($said['status'] ?? null) ? $said['status'] : null,
            ($said['fatal'] ?? false) === true,
            is_int($said['retryAfterMs'] ?? null) ? $said['retryAfterMs'] : null,
        );
    }

    /**
     * Writes the moment the next attempt may start into the claim file, and a
     * reason after it where there is one.
     *
     * The moment stays first and on its own line, so a file written before
     * reasons were kept, or by a worker that has none, reads the same.
     */
    private function waitUntil(float $until, ?RopiaError $failure = null): void
    {
        if ($this->held === null) {
            return;
        }
        $written = (string) $until;
        if ($failure !== null) {
            $written .= "\n" . json_encode([
                'code' => $failure->code(),
                'message' => $failure->getMessage(),
                'status' => $failure->status,
                'fatal' => $failure->fatal,
                'retryAfterMs' => $failure->retryAfterMs,
            ]);
        }
        ftruncate($this->held, 0);
        rewind($this->held);
        fwrite($this->held, $written);
        fflush($this->held);
    }

    private function release(): void
    {
        if ($this->held !== null) {
            flock($this->held, LOCK_UN);
            fclose($this->held);
            $this->held = null;
        }
    }
}
