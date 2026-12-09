<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Ruleset\RulesetError;

/**
 * Fetching the published ruleset a process checks itself against.
 *
 * Two requests: one to find where the version in use is published, one to
 * read it. They share a single budget, so checking cannot cost the caller
 * more time than it offered. Nothing is checked here; this only goes and
 * gets the copy everybody agrees on.
 */
final class PublishedCopy
{
    public function __construct(
        private readonly Poll $poll,
        private readonly Published $published,
    ) {
    }

    /**
     * @param float $seconds What the caller is willing to spend on both
     * requests together.
     * @param RopiaError|null $failure Set where Ropia refused, so a delay it
     * asked for is waited out rather than ignored.
     * @return array<string, mixed>|null Null where there was nothing to
     * fetch, the budget ran out, or Ropia could not be read.
     */
    public function within(float $seconds, ?RopiaError &$failure = null): ?array
    {
        $failure = null;
        $deadline = microtime(true) + $seconds;
        $remaining = static fn (): float => ($deadline - microtime(true)) * 1000;
        try {
            // Half to finding where it is published, or the second request
            // is left a millisecond to fetch it with.
            $url = $this->poll->whereThisVersionIsPublished(max(1, (int) round($remaining() / 2)));
            $left = $remaining();
            if ($url === null || $left <= 0) {
                // Nothing published, or the budget is gone. The next call
                // with time to spend picks it up.
                return null;
            }

            return $this->published->document($url, max(1, (int) round($left)));
        } catch (RopiaError $refused) {
            $failure = $refused;

            return null;
        } catch (RulesetError) {
            return null;
        }
    }
}
