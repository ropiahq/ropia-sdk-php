<?php

declare(strict_types=1);

namespace Ropia\Tests;

use DateTimeImmutable;
use Ropia\Device\Answers;
use Ropia\Evaluation\Evaluator;
use Ropia\Ruleset\Document;
use Ropia\Ruleset\Patch;
use stdClass;

/**
 * One config, with only the parts these checks care about set.
 *
 * @return array<string, mixed>
 */
function aConfig(string $key, mixed $value, mixed $override = null): array
{
    return [
        'availableOnDevices' => true,
        'configKey' => $key,
        'overrides' => $override === null ? [] : [['targetId' => 'acme-corp', 'value' => $override]],
        'type' => 'Json',
        'value' => $value,
    ];
}

/**
 * A config value is the customer's own JSON, and PHP cannot tell an empty
 * object from an empty list once both are arrays. A page that is handed the
 * wrong one of the two reads a type error, not a value.
 */
function configValuesKeepTheirType(Suite $suite): void
{
    $suite->group('config values');
    $written = [
        'empty object' => new stdClass(),
        'numbered object' => (object) ['0' => 'first', '1' => 'second'],
        'empty list' => [],
        'list' => ['first', 'second'],
        'nested' => (object) ['items' => [], 'seen' => new stdClass()],
    ];
    $configs = [];
    foreach (array_keys($written) as $at => $what) {
        $configs[] = aConfig('c' . $at, $written[$what], $written[$what]);
    }
    $text = Canonical::document(['configs' => $configs], version: 7);
    $document = Document::parse($text);

    foreach (array_values($written) as $at => $value) {
        $expected = (string) json_encode($value);
        $suite->same($expected, (string) json_encode($document['configs'][$at]['value']), 'a config whose value is a ' . array_keys($written)[$at] . ' is read as one');
        $suite->same($expected, (string) json_encode($document['configs'][$at]['overrides'][0]['value']), 'and so is the same value in an override');
    }

    $evaluator = new Evaluator($document);
    $answers = Answers::build($evaluator, 7, [], true, new DateTimeImmutable('2026-12-01T09:00:00Z'));
    /** @var object $given */
    $given = json_decode((string) json_encode($answers), false, 512, JSON_THROW_ON_ERROR);
    foreach (array_values($written) as $at => $value) {
        $suite->same(
            (string) json_encode($value),
            (string) json_encode($given->configs->{'c' . $at}->value),
            'a device is handed the ' . array_keys($written)[$at] . ' it was published with',
        );
    }

    $patch = Patch::parse((string) json_encode([
        'base' => 7,
        'checksum' => 'sha256:' . str_repeat('a', 64),
        'configs' => ['remove' => [], 'set' => [aConfig('c0', new stdClass())]],
        'publishedAt' => '2026-11-04T10:00:00.000Z',
        'version' => 8,
    ]));
    $suite->same('{}', (string) json_encode($patch['configs']['set'][0]['value']), 'and a patch that changes one keeps its type too');
}

/**
 * Maintenance ends at a moment, not at the top of a second. Reading the clock
 * to the whole second keeps a device refusing requests after it is over.
 */
function maintenanceEndsWhenItSays(Suite $suite): void
{
    $suite->group('config values');
    $text = Canonical::document(['maintenanceMode' => [
        'autoDisableAt' => '2026-12-01T09:00:00.500Z',
        'config' => ['httpResponse' => '503 Service Unavailable', 'maintenanceMessage' => '', 'retryAfterSeconds' => 300],
        'status' => 'active',
    ]], version: 7);
    $evaluator = new Evaluator(Document::parse($text));

    $during = Answers::build($evaluator, 7, [], true, new DateTimeImmutable('2026-12-01T09:00:00.400Z'));
    $suite->check($during['maintenance']['refuseRequests'], 'a device is told to refuse while maintenance is on');
    $after = Answers::build($evaluator, 7, [], true, new DateTimeImmutable('2026-12-01T09:00:00.900Z'));
    $suite->check(!$after['maintenance']['refuseRequests'], 'and told to stop in the same second it ends');
}
