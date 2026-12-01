<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

use RuntimeException;

/**
 * Raised inside an evaluation when the ruleset uses an operator, match mode,
 * targeting mode or exposure unit this SDK does not know.
 *
 * It never reaches the application: the flag answers its own fallback with
 * reason `ERROR`. A newer rule is never quietly treated as "no match", because
 * that would silently give the wrong answer rather than an obviously wrong one.
 */
final class UnknownValue extends RuntimeException
{
}
