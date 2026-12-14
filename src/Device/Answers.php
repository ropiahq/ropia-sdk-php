<?php

declare(strict_types=1);

namespace Ropia\Device;

use DateTimeImmutable;
use DateTimeZone;
use Ropia\Evaluation\Evaluator;
use stdClass;

/**
 * What an app on a user's device is given: values already decided, and the
 * reason for each. No rule, segment, target, salt, prerequisite or plan grant
 * reaches a device.
 */
final class Answers
{
    /**
     * How long a device may hold its answers before it asks again.
     *
     * This is the interval, not a bound. How long a change actually takes to
     * reach a page also depends on the request, on what happens when one is
     * refused, and on whether anybody is looking at the tab, none of which
     * anything here decides.
     */
    public const REFRESH_AFTER_SECONDS = 30;

    /**
     * Builds everything a device may see, in one pass over the ruleset this
     * process already holds. Makes no request to Ropia.
     *
     * A key whose switch for apps on users' devices is off is left out
     * altogether, so it reaches the page as unknown rather than as a value
     * somebody can read out of the HTML.
     *
     * @param array<string, mixed> $context Facts about the user, as for any
     * other evaluation. Your server's word, not the page's.
     * @param bool $entitlements Whether the page may be told what this user is
     * entitled to. Pass false where the page will refresh through a device key
     * that does not use signed contexts: Ropia answers such a key with no
     * entitlements at all, so what the page first showed would vanish.
     * @return array<string, mixed> The same shape `POST /v1/device/resolve`
     * answers with, ready for `json_encode`. An empty collection is a
     * `stdClass`, because an empty PHP array writes itself as `[]` and the
     * page expects `{}`.
     */
    public static function build(
        Evaluator $evaluator,
        int $version,
        array $context = [],
        bool $entitlements = true,
        ?DateTimeImmutable $now = null,
    ): array {
        $document = $evaluator->document;
        $at = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        // One of these for the whole set, not one per key: it reads the
        // context once and remembers what it has already decided.
        $about = $evaluator->about($context);

        $flags = [];
        foreach ($document['flags'] ?? [] as $flag) {
            if (($flag['availableOnDevices'] ?? false) !== true) {
                continue;
            }
            $key = (string) $flag['flagKey'];
            $result = $evaluator->flagAbout($key, $about, false);
            $flags[$key] = [
                'reason' => $result->reason->value,
                'ruleId' => $result->ruleId,
                'value' => $result->value,
                'variantId' => $result->variantId,
            ];
        }

        $configs = [];
        foreach ($document['configs'] ?? [] as $config) {
            if (($config['availableOnDevices'] ?? false) !== true) {
                continue;
            }
            $key = (string) $config['configKey'];
            $result = $evaluator->configAbout($key, $about, null);
            $configs[$key] = ['reason' => $result->reason->value, 'value' => $result->value];
        }

        $killSwitches = [];
        foreach ($document['killSwitches'] ?? [] as $kill) {
            if (($kill['availableOnDevices'] ?? false) !== true) {
                continue;
            }
            $key = (string) $kill['killSwitchKey'];
            $killSwitches[$key] = $evaluator->killSwitch($key)->value;
        }

        // Null, not empty. An absence somebody can see beats an empty object
        // nobody can tell apart from "you are entitled to nothing".
        $allowed = null;
        if ($entitlements) {
            $allowed = [];
            foreach ($document['entitlements'] ?? [] as $entitlement) {
                if (($entitlement['availableOnDevices'] ?? false) !== true) {
                    continue;
                }
                $key = (string) $entitlement['entitlementKey'];
                $result = $evaluator->entitlementAbout($key, $about);
                $allowed[$key] = [
                    'reason' => $result->reason->value,
                    'ruleId' => null,
                    'value' => $result->value,
                    'variantId' => null,
                ];
            }
        }

        return [
            'configs' => self::map($configs),
            'entitlements' => $allowed === null ? null : self::map($allowed),
            'environment' => (string) ($document['environmentKey'] ?? ''),
            'flags' => self::map($flags),
            'generatedAt' => self::rfc3339($at),
            'killSwitches' => self::map($killSwitches),
            'maintenance' => self::maintenance($evaluator, $at),
            'refreshAfterSeconds' => self::REFRESH_AFTER_SECONDS,
            'version' => $version,
        ];
    }

    /** RFC 3339 in UTC, to the second: what Ropia writes and what it reads. */
    public static function rfc3339(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @param array<string, mixed> $entries
     * @return array<string, mixed>|stdClass
     */
    private static function map(array $entries): array|stdClass
    {
        return $entries === [] ? new stdClass() : $entries;
    }

    /** @return array<string, mixed> */
    private static function maintenance(Evaluator $evaluator, DateTimeImmutable $at): array
    {
        // format('U.u'), not getTimestamp(): a whole second here keeps a
        // device refusing requests for up to a second after maintenance ends.
        $refusing = $evaluator->maintenance(((float) $at->format('U.u')) * 1000)->value;
        if (!$refusing) {
            return ['httpResponse' => '', 'message' => '', 'refuseRequests' => false, 'retryAfterSeconds' => 0];
        }
        $config = $evaluator->document['maintenanceMode']['config'] ?? [];

        return [
            'httpResponse' => (string) ($config['httpResponse'] ?? ''),
            'message' => (string) ($config['maintenanceMessage'] ?? ''),
            'refuseRequests' => true,
            'retryAfterSeconds' => (int) ($config['retryAfterSeconds'] ?? 0),
        ];
    }
}
