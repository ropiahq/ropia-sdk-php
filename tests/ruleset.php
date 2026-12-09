<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Evaluation\Evaluator;
use Ropia\Reason;
use Ropia\Ruleset\Document;
use Ropia\Ruleset\Patch;
use Ropia\Ruleset\RulesetError;

/** Covers reading a ruleset the server sent, and refusing one that was damaged. */
function documents(Suite $suite): void
{
    $suite->group('document');
    $text = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 7);

    $document = Document::parse($text);
    $suite->same(7, $document['version'], 'a document the server wrote is accepted');
    $suite->same(
        Reason::ELIGIBLE,
        (new Evaluator($document))->flag('harbour-map', [], false)->reason,
        'and the flags in it answer evaluations',
    );

    $suite->check(
        refused(static fn () => Document::parse(str_replace('harbour-map', 'harbour-maq', $text))),
        'a document changed after it was signed is refused',
    );
    $suite->check(refused(static fn () => Document::parse('not json')), 'text that is not JSON is refused');
    $suite->check(
        refused(static fn () => Document::parse(str_replace('"schemaVersion":1', '"schemaVersion":2', $text))),
        'a document written for another schema is refused',
    );
    $suite->check(
        refused(static fn () => Document::parse(str_replace('"flags":[', '"flagz":[', $text))),
        'a document missing a collection is refused',
    );
    $suite->same(
        'This SDK reads ruleset schema 1; the server sent 2.',
        message(static fn () => Document::parse(str_replace('"schemaVersion":1', '"schemaVersion":2', $text))),
        'and says which schema it read and which it got',
    );
}

/** Covers turning the version held into the next one. */
function patches(Suite $suite): void
{
    $suite->group('patch');
    $held = Document::parse(Canonical::document([
        'flags' => [Canonical::flag('harbour-map'), Canonical::flag('tide-table')],
    ], version: 7));

    $patch = Patch::parse((string) json_encode([
        'base' => 7,
        'checksum' => 'sha256:' . str_repeat('a', 64),
        'flags' => [
            'remove' => ['tide-table'],
            'set' => [Canonical::flag('harbour-map', ['enabled' => false]), Canonical::flag('ferry-times')],
        ],
        'publishedAt' => '2026-11-04T11:00:00.000Z',
        'version' => 8,
    ]));
    $patched = Patch::applyTo($held, $patch);
    $evaluator = new Evaluator($patched);

    $suite->same(8, $patched['version'], 'a patch moves the document to the version it makes');
    $suite->same(2, count($patched['flags']), 'one flag removed and one added leaves the count');
    $suite->same(
        Reason::ENVIRONMENT_OFF,
        $evaluator->flag('harbour-map', [], false)->reason,
        'a changed flag replaces the one it supersedes',
    );
    $suite->same(Reason::NOT_FOUND, $evaluator->flag('tide-table', [], false)->reason, 'a removed flag is gone');

    // A patch says which document it was worked out from. Applying one to a
    // different document at the same version would leave this process holding
    // content nobody else has, under a version everybody shares.
    $forAnother = Patch::parse((string) json_encode([
        'base' => 7,
        'baseChecksum' => 'sha256:' . str_repeat('b', 64),
        'checksum' => 'sha256:' . str_repeat('c', 64),
        'flags' => ['remove' => [], 'set' => [Canonical::flag('harbour-map', ['enabled' => false])]],
        'publishedAt' => '2026-11-04T11:00:00.000Z',
        'version' => 8,
    ]));
    $suite->check(
        refused(static fn () => Patch::applyTo($held, $forAnother)),
        'a patch worked out from a different document at that version is refused',
    );
    $forThisOne = Patch::parse((string) json_encode([
        'base' => 7,
        'baseChecksum' => $held['checksum'],
        'checksum' => 'sha256:' . str_repeat('c', 64),
        'flags' => ['remove' => [], 'set' => [Canonical::flag('harbour-map', ['enabled' => false])]],
        'publishedAt' => '2026-11-04T11:00:00.000Z',
        'version' => 8,
    ]));
    $suite->same(8, Patch::applyTo($held, $forThisOne)['version'], 'and one worked out from this document is taken');

    // Two rulesets that say the same thing, held in different orders. One
    // built by applying changes arrives in a different order from one that
    // was downloaded whole, and they must still read as the same.
    $first = Document::parse(Canonical::document([
        'flags' => [Canonical::flag('harbour-map'), Canonical::flag('tide-table')],
    ], version: 9));
    $reordered = Document::parse(Canonical::document([
        'flags' => [Canonical::flag('tide-table'), Canonical::flag('harbour-map')],
    ], version: 9));
    $suite->check(Document::sameRules($first, $reordered), 'the order a collection is held in is not a difference');

    $changed = Document::parse(Canonical::document([
        'flags' => [Canonical::flag('harbour-map', ['enabled' => false]), Canonical::flag('tide-table')],
    ], version: 9));
    $suite->check(!Document::sameRules($first, $changed), 'but a flag that answers differently is');
    $suite->same(Reason::ELIGIBLE, $evaluator->flag('ferry-times', [], false)->reason, 'a new flag is there');
    $suite->same(
        'inactive',
        $patched['maintenanceMode']['status'],
        'a patch that says nothing about maintenance leaves it alone',
    );
    $suite->same(7, $held['version'], 'and the document held is not changed');

    $suite->check(
        refused(static fn () => Patch::parse('{"base":7,"version":9,"checksum":"x","publishedAt":"t"}')),
        'a patch that skips a version is refused',
    );
    $suite->check(
        refused(static fn () => Patch::parse('{"base":7,"version":8,"checksum":"x","publishedAt":"t","flags":{"set":[]}}')),
        'a patch whose changes are incomplete is refused',
    );
}

/**
 * Ropia has published documents that leave a field out: the live walkthrough
 * ruleset carries conditions with no `ignoreCase`. An SDK that warned or
 * stopped on one would be worse than useless, so a sparse document must answer
 * exactly as a full one does.
 */
function aSparseDocumentIsRead(Suite $suite): void
{
    $suite->group('document');
    $sparse = new Evaluator([
        'flags' => [[
            'flagKey' => 'harbour-map',
            'enabled' => true,
            'targeting' => [
                'mode' => 'rules',
                'noMatch' => 'off',
                'rules' => [[
                    'id' => 'r',
                    'match' => 'all',
                    'conditions' => [['attribute' => 'plan', 'operator' => 'equals', 'value' => 'pro-annual']],
                ]],
            ],
        ]],
    ]);

    $matched = $sparse->flag('harbour-map', ['plan' => 'pro-annual'], false);
    $suite->same(Reason::ELIGIBLE, $matched->reason, 'a condition with no ignoreCase still matches');
    $suite->same('r', $matched->ruleId, 'and names the rule that matched');
    $suite->same(
        Reason::NO_MATCH,
        $sparse->flag('harbour-map', ['plan' => 'PRO-ANNUAL'], false)->reason,
        'and still compares case for case'
    );
    $suite->same(
        Reason::NOT_FOUND,
        $sparse->flag('ghost', [], false)->reason,
        'a document with no configs or segments answers rather than failing',
    );
    $suite->check(!$sparse->maintenance(microtime(true) * 1000)->value, 'and one with no maintenance mode refuses nothing');
}

/** Whether a call refused what it was given. */
function refused(callable $call): bool
{
    return message($call) !== null;
}

/** The refusal a call gave, or null when it did not refuse. */
function message(callable $call): ?string
{
    try {
        $call();

        return null;
    } catch (RulesetError $refusal) {
        return $refusal->getMessage();
    }
}
