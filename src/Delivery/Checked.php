<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/** Ropia's word that a version was the newest. Only this makes rules fresh. */
final class Checked
{
    public const HEADER = 'x-ropia-checked';

    public function __construct(
        public readonly string $environmentKey,
        public readonly int $version,
        public readonly float $at,
    ) {
    }

    /** Counted from when asked, so rules can only look older than they are. */
    public static function said(mixed $said, Moment $asked): ?self
    {
        if (!is_string($said) || preg_match('/^(\S+) (\d{1,18}) (-?\d{1,18})$/D', $said, $parts) !== 1) {
            return null;
        }

        return new self($parts[1], (int) $parts[2], min($asked->wall + (int) $parts[3] / 1000, microtime(true)));
    }

    /** Exactly this version: held rules can be newer than Ropia's, as after a restore. */
    public function isAbout(Snapshot $held): bool
    {
        return $this->environmentKey === $held->environmentKey() && $this->version === $held->version();
    }

    public function standsFor(Snapshot $held): bool
    {
        return $this->environmentKey === $held->environmentKey() && $this->version <= $held->version();
    }

    /** A kept time still to come was written before the clock was set back. */
    public function isLaterThan(?float $kept): bool
    {
        return $kept === null || $this->at > $kept || $kept > microtime(true) + 1;
    }
}
