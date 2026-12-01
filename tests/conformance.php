<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\ConfigResult;
use Ropia\Evaluation\Evaluator;
use Ropia\Evaluation\Point;
use Ropia\Evaluation\Timestamp;
use Ropia\FlagResult;

/**
 * Runs the SDK conformance suite: the same documents and contexts every Ropia
 * SDK is measured against. A case whose expectation leaves out `ruleId` or
 * `variantId` must come back without one.
 */
function conformance(Suite $suite): void
{
    $directory = dirname(__DIR__) . '/conformance/v1';
    $files = glob($directory . '/*.json');
    sort($files);
    $suite->check(count($files) >= 10, 'the suite is complete', count($files) . ' files found in ' . $directory);

    $cases = 0;
    foreach ($files as $file) {
        /** @var array{document: array<string, mixed>, cases: list<array<string, mixed>>} $suiteFile */
        $suiteFile = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $evaluator = new Evaluator($suiteFile['document']);
        $suite->group(basename($file));
        foreach ($suiteFile['cases'] as $case) {
            $suite->same(
                json_encode(expected($case['expect'])),
                json_encode(answered($evaluator, $case)),
                $case['name'],
            );
            $cases++;
        }
    }
    $suite->group('');
    $suite->check($cases >= 256, 'the suite is complete', "$cases cases run");
}

/**
 * Makes the call one case describes.
 *
 * @param array<string, mixed> $case
 * @return array<string, mixed> The answer, in the shape a case's expectation
 * is written in.
 */
function answered(Evaluator $evaluator, array $case): array
{
    switch ($case['call']) {
        case 'flag':
            return flagAnswer($evaluator->flag($case['key'], $case['context'] ?? [], $case['default']));
        case 'config':
            $config = $evaluator->config($case['key'], $case['context'] ?? [], $case['default']);

            return ['value' => $config->value, 'reason' => $config->reason->value];
        case 'entitlement':
            $entitlement = $evaluator->entitlement($case['key'], $case['context'] ?? []);

            return ['value' => $entitlement->value, 'reason' => $entitlement->reason->value];
        case 'killSwitch':
            $killSwitch = $evaluator->killSwitch($case['key']);

            return ['value' => $killSwitch->value, 'reason' => $killSwitch->reason->value];
        case 'maintenance':
            $maintenance = $evaluator->maintenance(Timestamp::milliseconds($case['now']));

            return ['value' => $maintenance->value, 'reason' => $maintenance->reason->value];
        default:
            return ['point' => Point::of($case['namespace'], $case['key'], $case['salt'], $case['unit'])];
    }
}

/**
 * @return array<string, mixed> The flag's answer, carrying only the ids that
 * applied, so a case expecting none fails if one appears.
 */
function flagAnswer(FlagResult $result): array
{
    $answer = ['value' => $result->value, 'reason' => $result->reason->value];
    if ($result->ruleId !== null) {
        $answer['ruleId'] = $result->ruleId;
    }
    if ($result->variantId !== null) {
        $answer['variantId'] = $result->variantId;
    }

    return $answer;
}

/**
 * @param array<string, mixed> $expect
 * @return array<string, mixed> The expectation with its keys in the order
 * {@see answered} writes them, so the two compare as text.
 */
function expected(array $expect): array
{
    $order = ['value', 'reason', 'ruleId', 'variantId', 'point'];
    $ordered = [];
    foreach ($order as $key) {
        if (array_key_exists($key, $expect)) {
            $ordered[$key] = $expect[$key];
        }
    }

    return $ordered;
}
