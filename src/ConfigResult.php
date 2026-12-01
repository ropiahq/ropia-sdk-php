<?php

declare(strict_types=1);

namespace Ropia;

/** A config's value for a context, and what decided it. */
final class ConfigResult
{
    public function __construct(
        /** The value, of whatever type the console holds it as. */
        public readonly mixed $value,
        /** Which step decided it. */
        public readonly Reason $reason,
    ) {
    }
}
