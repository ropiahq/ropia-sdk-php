<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Ruleset\Document;
use Ropia\Ruleset\RulesetError;

/** A ruleset arriving from anywhere: read, proved to be what its checksum says, or refused in plain words. */
final class Incoming
{
    /**
     * @return array<string, mixed> The document, ready for an evaluator.
     * @throws RopiaError With code `RULESET_REJECTED` when it cannot be read,
     * or is not the content its checksum was taken over. The ruleset already
     * in use keeps answering evaluations either way.
     */
    public static function document(string $text): array
    {
        try {
            return Document::parse($text);
        } catch (RulesetError $refusal) {
            throw new RopiaError('RULESET_REJECTED', $refusal->getMessage(), cause: $refusal);
        }
    }
}
