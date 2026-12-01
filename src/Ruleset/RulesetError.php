<?php

declare(strict_types=1);

namespace Ropia\Ruleset;

use RuntimeException;

/**
 * A ruleset that cannot be used: not valid JSON, written for a schema this SDK
 * does not read, incomplete, or carrying a checksum that does not match its
 * content. The document already in use keeps answering evaluations.
 */
final class RulesetError extends RuntimeException
{
}
