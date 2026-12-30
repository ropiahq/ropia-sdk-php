<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\Checked;
use Ropia\Delivery\FileStore;
use Ropia\Delivery\Pool;
use Ropia\Delivery\Snapshot;
use Ropia\Delivery\Store;
use Ropia\Ruleset\Document;

function sharedFreshness(Suite $suite): void
{
    $suite->group('shared freshness');
    wordAboutOtherRulesIsNotTaken($suite);
    wordLeftByNewerRulesIsNotTaken($suite);
    processesSharingAFileNeverMakeOldRulesNew($suite);
    aStoreOfYourOwnCarriesTheWord($suite);
}

function wordAboutOtherRulesIsNotTaken(Suite $suite): void
{
    $directory = scratch();
    foreach ([storeAged(5 * MINUTE), new FileStore($directory, 'one')] as $store) {
        if ($store instanceof FileStore) {
            $store->write(new Snapshot(Document::parse(switches()), microtime(true), checked: microtime(true) - 300));
        }
        $store->checked(new Checked('production', 4, microtime(true)));
        $store->checked(new Checked('production', 2, microtime(true)));
        $store->checked(new Checked('staging', 3, microtime(true)));
        $suite->check($store->read()?->ageMs() > MINUTE, 'word about another version, or another environment, is not about these rules');
        $store->write(new Snapshot(Document::parse(switches(4)), microtime(true)));
        $suite->check($store->read()?->ageMs() > MINUTE, 'newer rules are as fresh as the ones they replace');
        $store->checked(new Checked('production', 4, microtime(true)));
        $suite->check($store->read()?->ageMs() < MINUTE, 'and then the word is about them');
        $store->checked(new Checked('production', 4, microtime(true) - 300));
        $suite->check($store->read()?->ageMs() < MINUTE, 'and older word does not replace it');
        $store->replace(new Snapshot(Document::parse(Canonical::document(['environmentKey' => 'staging'], version: 9)), microtime(true)), $store->read()?->revision);
        $suite->same([9, null], [$store->read()?->version(), $store->read()?->ageMs()], 'rules of another environment start unknown');
    }
}

function wordLeftByNewerRulesIsNotTaken(Suite $suite): void
{
    [$from, $to] = [scratch(), scratch()];
    (new FileStore($from, 'one'))->write(new Snapshot(Document::parse(switches(5)), microtime(true)));
    (new FileStore($from, 'one'))->checked(new Checked('production', 5, microtime(true)));
    (new FileStore($to, 'one'))->write(new Snapshot(Document::parse(switches()), microtime(true)));
    foreach (glob("$from/*.checked") ?: [] as $kept) {
        copy($kept, "$to/" . basename($kept));
    }
    $suite->check((new FileStore($from, 'one'))->read()?->ageMs() < MINUTE, 'the word is kept beside the rules it is about');
    $suite->same([3, null], [(new FileStore($to, 'one'))->read()?->version(), (new FileStore($to, 'one'))->read()?->ageMs()], 'and says nothing of older ones');
}

function processesSharingAFileNeverMakeOldRulesNew(Suite $suite): void
{
    if (!function_exists('pcntl_fork')) {
        return;
    }
    $directory = scratch();
    $old = new Snapshot(Document::parse(switches(3)), microtime(true), checked: microtime(true) - 600);
    $new = Document::parse(switches(4));
    $store = new FileStore($directory, 'one');
    $wrong = 0;
    for ($round = 0; $round < 60; $round++) {
        array_map(unlink(...), glob($directory . '/one.*') ?: []);
        $store->write($old);
        $child = pcntl_fork();
        if ($child === 0) {
            usleep(random_int(0, 300));
            (new FileStore($directory, 'one'))->write(new Snapshot($new, microtime(true), checked: microtime(true)));
            posix_kill(getmypid(), SIGKILL);
        }
        do {
            $seen = $store->read();
            $wrong += $seen?->version() === 3 && $seen->ageMs() !== null && $seen->ageMs() < MINUTE ? 1 : 0;
        } while (pcntl_waitpid($child, $status, WNOHANG) === 0);
        $wrong += $store->read()?->version() === 4 && $store->read()->ageMs() < MINUTE ? 0 : 1;
    }
    $suite->same(0, $wrong, 'no reader sees old rules with a new time');
}

function aStoreOfYourOwnCarriesTheWord(Suite $suite): void
{
    $own = new class () implements Store {
        public string $kept = '';

        public function read(): ?Snapshot
        {
            return $this->kept === '' ? null : unserialize($this->kept);
        }

        public function write(Snapshot $snapshot): void
        {
            $this->kept = serialize($snapshot);
        }

        public function confirm(): void
        {
        }

        public function claimRefresh(int $quietSeconds): bool
        {
            return true;
        }

        public function refreshSucceeded(): void
        {
        }

        public function refreshFailed(): void
        {
        }

        public function pool(string $proposedHostId): Pool
        {
            return new Pool($proposedHostId, microtime(true));
        }
    };
    clientOf($own, polled(word(3)))->connect();
    $beside = clientOf($own);
    $beside->connect();
    $suite->check(!$beside->isKilled('ks_payouts', blockUnlessCheckedWithinMs: MINUTE), 'the next worker to read an application\'s own store knows how fresh the rules are');

    $own->kept = (string) preg_replace('/s:7:"checked";d:[^;]+;/', '', str_replace('":6:{', '":5:{', $own->kept));
    $own->kept = str_replace(':"Ropia\Delivery\Snapshot":5:', ':"Ropia\Delivery\Snapshot":4:', $own->kept);
    $upgraded = $own->read();
    $suite->same([3, null, null], [$upgraded?->version(), $upgraded?->ageMs(), $upgraded?->checkedAt()], 'one kept by an earlier version is read, and not taken for new');
    $suite->same(null, $upgraded?->with(revision: 2)->ageMs(), 'nor once it is stored again');
}
