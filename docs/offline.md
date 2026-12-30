# When Ropia cannot be reached

What answers, what is checked, and what the SDK does not promise about a
ruleset built from changes rather than received whole. The short version is in
the [README](../README.md#when-ropia-cannot-be-reached).

Nothing stops. Every call answers from the ruleset already held, and a process
that has never held one answers what you said to answer while unknown.

```php
$status = $ropia->status();
$status->version;      // the ruleset answering evaluations
$status->publishedAt;  // when Ropia published it
$status->checkedAt;    // when Ropia last said it is the newest
$status->connected;    // whether the last contact succeeded
$status->updates;      // 'poll' or 'stream'
$status->gaveUp;       // true when the credential or an option must change
$status->lastError;    // what went wrong, or null
```

A whole ruleset that is not the content its checksum was taken over is never
used, and the one already held keeps answering.

A change sent on its own cannot be checked the same way: the ruleset it makes
was never received whole, so there is nothing to take a checksum over. Two
things stand in for it. Every change says which ruleset it was worked out
from, and one meant for any other is refused. And after twenty changes have
been taken this way, `bin/ropia-sync` schedules a check: at the next quiet
moment it fetches the published ruleset and compares. If they differ, the
published one replaces what was held and the difference is recorded.

**Twenty is when it starts trying, not how far wrong it can go.** Until a
check succeeds, what the changes built is unverified, and there is no limit on
how long that lasts:

- the check is taken at a heartbeat, so a stream that goes quiet without one
  leaves it owed;
- it needs a published ruleset to compare against, so nothing published, a
  publication that lags, or a Ropia that cannot be reached leaves nothing to
  check;
- a check that cannot be made waits longer before the next attempt;
- a call that asks only for what has already arrived never spends the two
  requests a check costs, so a worker fitting Ropia between jobs leaves it to
  the sync command.

What you get is best effort: a change is believed, and the SDK keeps trying to
find out whether it should have been.

### When not knowing is not good enough

`isKilled('ks_payouts', blockUnlessCheckedWithinMs: 60_000)` goes by when Ropia
last said the rules are the newest, not by when they arrived. That is kept in a
file beside the ruleset, so every worker knows it.
`isAllowed('exports', $context, denyUnlessCheckedWithinMs: 60_000)` goes by the
same time, and refuses where the kill switch would block. A few things follow:

- **Restart `ropia-sync` when you upgrade to 0.2.0.** One still running the old
  version keeps the rules current but does not write down when Ropia said so,
  and work with either limit stays blocked.
- **Upgrade a relay to 0.2.0 too**, for the same reason.
- **After a quiet spell, the first requests may be blocked for a moment.** One
  of them asks Ropia, and the others answer from the older copy until it is
  back. With `ropia-sync` running this does not happen.
- **A store of your own must keep the time too.** One that serializes the whole
  `Snapshot` already does. One that saves its fields must save
  `$snapshot->checked()` as well, and give it back as `checked:` when it builds
  the `Snapshot`. Without it, only the process that asked Ropia can run this
  work. To take the word that comes with every heartbeat as well, implement
  `Ropia\Delivery\Dated`.
- **The time is this machine's clock**, because that is the only one its
  processes share. If someone sets the clock back, rules look newer by as much
  until Ropia is heard from again.
