<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/** Both clocks, because the wall clock can be set and the steady one stops in sleep. */
final class Moment
{
    private const APART_SECONDS = 5.0;

    public function __construct(
        public readonly float $wall,
        private readonly float $steady,
    ) {
    }

    public static function now(): self
    {
        return new self(microtime(true), hrtime(true) / 1e9);
    }

    public function clocksParted(): bool
    {
        return abs((microtime(true) - $this->wall) - (hrtime(true) / 1e9 - $this->steady)) > self::APART_SECONDS;
    }
}
