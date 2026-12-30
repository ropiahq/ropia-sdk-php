<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\MemoryStore;
use Ropia\Delivery\Snapshot;
use Ropia\Reason;
use Ropia\Result;
use Ropia\Ropia;
use Ropia\Ruleset\Document;

function allowing(Suite $suite): void
{
    $suite->group('access that must be recent');
    accessIsRefusedOnceTheRulesAreTooOld($suite);
}

function exportsCheckedAgo(?int $ms): Ropia
{
    $rules = Canonical::document(['entitlements' => [
        ['entitlementKey' => 'exports', 'active' => true, 'overrides' => [], 'planAccess' => ['Free' => false, 'Pro' => true]],
    ]], version: 3);
    $checked = $ms === null ? null : microtime(true) - $ms / 1000;
    $store = new MemoryStore();
    $store->write(new Snapshot(Document::parse($rules), microtime(true), checked: $checked));

    return clientOf($store);
}

function accessIsRefusedOnceTheRulesAreTooOld(Suite $suite): void
{
    $pro = ['plan' => 'Pro'];
    $client = exportsCheckedAgo(1_000);
    $before = $client->isAllowedDetail('exports', $pro, MINUTE);
    $suite->same([false, Reason::NOT_FOUND, null], [$before->value, $before->reason, $before->rulesAgeMs], 'before any rules arrive it is refused as unknown');
    $client->connect();
    $suite->check($client->isAllowed('exports', $pro, denyUnlessCheckedWithinMs: MINUTE), 'and allowed once the rules are recent');

    $old = exportsCheckedAgo(MINUTE + 1_000);
    $old->connect();
    $answer = $old->isAllowedDetail('exports', $pro, MINUTE);
    $suite->same([false, Reason::RULES_TOO_OLD], [$answer->value, $answer->reason], 'rules that are too old refuse it, and say why');
    $suite->check($answer instanceof Result, 'code typed for the answer 0.1 gave still works');
    $suite->check($answer->rulesAgeMs > MINUTE, 'with how old they are', (string) $answer->rulesAgeMs);
    $suite->check($old->isAllowed('exports', $pro), 'a caller who set no limit is answered as before');
    $suite->same(Reason::PLAN_ACCESS, $old->isAllowedDetail('exports', ['plan' => 'Free'], MINUTE)->reason, 'a refusal keeps its own reason');

    $unsaid = exportsCheckedAgo(null);
    $unsaid->connect();
    $suite->same(Reason::RULES_TOO_OLD, $unsaid->isAllowedDetail('exports', $pro, MINUTE)->reason, 'rules of unknown age are not recent');
}
