<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

/** One report, in the shape Ropia checks it against. */
final class Batch
{
    /**
     * Builds the report for a window of counting.
     *
     * @param float $now Milliseconds since the epoch.
     * @param int|null $rulesetVersion The version the counts were made
     * against, or null when none was held.
     * @return array<string, mixed> Ready to be sent as JSON.
     */
    public static function of(Counts $counts, float $now, ?int $rulesetVersion): array
    {
        $batch = [
            'batchId' => Ulid::at($now),
            'rulesetVersion' => $rulesetVersion,
            'windowStart' => Window::at(Window::startedAt($counts->since, $now)),
            'windowEnd' => Window::at(Window::endedAt($counts->since, $now)),
        ] + $counts->reported();

        foreach (['exposures', 'goals'] as $optional) {
            if ($batch[$optional] === []) {
                unset($batch[$optional]);
            }
        }

        return $batch;
    }
}
