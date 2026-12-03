# ropia/php

The Ropia server SDK for PHP: flags, configs, entitlements, kill switches and
maintenance mode, decided inside your own process.

Your application asks a question and gets an answer from memory. Nothing waits
on the network, and nothing raises: if Ropia cannot be reached, every call
answers what you said to answer while the ruleset is unknown.

## Install

```sh
composer require ropia/php
```

PHP 8.2 or newer, with curl and json.

## Start it once

Create one client while your application starts, and keep it.

```php
use Ropia\App;
use Ropia\Options;
use Ropia\Ropia;

$ropia = new Ropia(new Options(
    clientId: $_ENV['ROPIA_CLIENT_ID'],
    clientSecret: $_ENV['ROPIA_CLIENT_SECRET'],
    app: new App(name: 'harbour-api'),
));

$ropia->connect();
```

`connect()` returns whether a ruleset is held. It never raises: your
application starts whether or not Ropia is reachable.

Both credentials come from an SDK credential in the Ropia console. The
credential decides which environment this process reads.

## Ask it wherever your app decides something

```php
if ($ropia->isOn('harbour-map', ['userId' => $user->id, 'country' => 'GB'])) {
    // the new map
}

$pageSize = $ropia->config('checkout-page-size', 20, $context);

if (!$ropia->isAllowed('tide-charts', $context)) {
    return $this->upgradePrompt();
}

if ($ropia->isKilled('ferry-booking')) {
    return $this->bookingUnavailable();
}

$maintenance = $ropia->maintenance();
if ($maintenance->refuseRequests) {
    return response($maintenance->message, $maintenance->httpResponse)
        ->header('Retry-After', $maintenance->retryAfterSeconds);
}
```

## What each call gives you

| Call | Answers | While unknown |
| --- | --- | --- |
| `isOn($key, $context, $whenUnknown)` | whether this flag is on for this context | `$whenUnknown` |
| `config($key, $whenUnknown, $context)` | the config's value | `$whenUnknown` |
| `isAllowed($key, $context)` | whether this context may use the entitlement | denied |
| `isKilled($key)` | whether the guarded path is blocked | not blocked |
| `maintenance()` | whether to refuse requests, and what to answer with | does not refuse |

The first three each have a twin that also tells you what decided the answer:
`isOnDetail`, `configDetail`, `isAllowedDetail`.

**Use `isOnDetail` for a flag behind an experiment.** The `variantId` is the
one thing an experiment exists to produce, and without it you have nothing to
join your own measurements against.

```php
$answer = $ropia->isOnDetail('one-tap-checkout', $context);
$analytics->track('checkout_shown', [
    'userId' => $user->id,
    'variantId' => $answer->variantId,
    'reason' => $answer->reason->value,
]);
```

## The facts your app sends

The context is facts about the person asking, as an array:

```php
['userId' => 'u_8831', 'country' => 'GB', 'plan' => 'Pro', 'appVersion' => '4.2.0']
```

If a key would not appear in your own user record, it does not belong there.
The context never says how to decide: your application says who is asking, and
the console says what happens to them.

A nested array becomes a dotted path, so `['user' => ['country' => 'GB']]` is
matched by a rule on `user.country`. `userId`, `sessionId` and `targetId` are
read from the top level only, because they are what a rollout or an experiment
splits by.

## How changes reach your app

PHP ends the process when the request ends, so there is nothing for a stream to
be held by. This SDK therefore defaults to `updates: 'poll'`, where every other
Ropia SDK defaults to `'stream'`.

Polling here does not mean a request per evaluation, or even one per web
request. The ruleset is kept in a store shared by every worker. A request
refreshes it only when the copy held is older than `pollIntervalMs` (30 seconds
by default), and only one worker does that while the rest keep answering from
the copy they already have. If Ropia cannot be reached, the failed attempt
quietens the whole pool for a while, so an outage costs one slow request rather
than one per worker.

Call `connect()` again whenever you want the newest ruleset. It reaches the
network only when the copy held is due a refresh, so a worker can call it at
the top of every job.

### Changes in under a second

Run the sync command beside your application:

```sh
ROPIA_CLIENT_ID=... ROPIA_CLIENT_SECRET=... ROPIA_APP_NAME=harbour-api \
  ROPIA_STORE_DIR=/var/lib/ropia \
  php vendor/bin/ropia-sync
```

It holds the stream, writes each new version into the shared store, and says
on every heartbeat that the version there is still the newest. Your web
requests then read that copy and never poll at all. If the command stops,
they notice within one `pollIntervalMs` and go back to polling by themselves.

Two things decide whether it works:

- **Run it as the same user as your PHP workers.** The ruleset file is
  readable only by the user that wrote it, because it says what every customer
  of your workspace may use.
- **Set `ROPIA_STORE_DIR`, and the same path as `storeDirectory` in your
  application.** The default is the system temporary directory, and systemd
  gives a PHP-FPM pool a private one, so the command and your requests would
  each have their own and never meet.

It reads `ROPIA_CLIENT_ID`, `ROPIA_CLIENT_SECRET` and `ROPIA_APP_NAME`, and
optionally `ROPIA_BASE_URL`, `ROPIA_ENVIRONMENT`, `ROPIA_STORE_DIR`,
`ROPIA_REGION` and `ROPIA_INSTANCE_NAME`. It stops on `SIGTERM` and `SIGINT`,
and exits 1 if Ropia refuses the credential, because nothing will improve
until that changes.

### Holding the stream yourself

In a process that lives — a worker, a command, FrankenPHP in worker mode —
ask for the stream with `updates: 'stream'` and give it time with `listen()`:

```php
while ($job = $queue->next()) {
    $ropia->listen(0.0);   // takes in whatever has arrived
    $this->handle($job);
}
```

`listen($seconds)` waits that long for Ropia to say something. Zero does not
wait, but it does take one turn, so a loop like this keeps up without ever
sitting idle. The first call opens the stream, so it takes as long as
connecting takes; the ones after it come back as soon as there is nothing
more to read. Pass a longer time in a process whose only job is to keep the
ruleset current.

Asking for `updates: 'stream'` under PHP-FPM is refused when the client is
built, rather than quietly turned into polling: a customer who asked for
streaming and silently got thirty-second polling would find out from a kill
switch that did not arrive.

## When Ropia cannot be reached

Nothing stops. Every call answers from the ruleset already held, and a process
that has never held one answers what you said to answer while unknown.

```php
$status = $ropia->status();
$status->version;      // the ruleset answering evaluations
$status->publishedAt;  // when Ropia published it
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

## Where the ruleset is kept

By default, a file in the system temporary directory, readable only by the
user running PHP. Every worker in the pool shares it, and so does the sync
command.

Set `storeDirectory:` to keep it somewhere else, or pass `store:` with your
own implementation of `Ropia\Delivery\Store`. `MemoryStore` is there for a
process that keeps the ruleset to itself, and for tests.

Ropia counts a runtime by its environment, service and host id, so the identity
reported belongs to the pool rather than to one worker: fifty workers are one
runtime, not fifty. The first worker to start settles it and keeps it in the
store.

## Options

| Option | Meaning |
| --- | --- |
| `clientId`, `clientSecret` | how this app signs in. Required |
| `app` | how this process names itself in the console. Required |
| `baseUrl` | where Ropia is. Defaults to `https://api.ropia.co`; pass it only for a relay or a Ropia you host |
| `environment` | the environment this process is meant to read, to catch a credential configured in the wrong place |
| `updates` | `poll` (the default here) or `stream` |
| `storeDirectory` | where the ruleset file is kept. Set it when `bin/ropia-sync` and your application do not share a temporary directory |
| `store` | where the ruleset lives between requests, if a file is not what you want |
| `pollIntervalMs` | how old the copy held may be before a request refreshes it. Default 30 s |
| `requestTimeoutMs` | how long any one request may take. Default 5 s |
| `reportUsage` | report how often each flag was checked. On by default |
| `reportAttributeNames` | also report the names and types of your context's attributes, never their values. Off by default, because a context key can itself be a person |
| `recordExperimentAssignments` | also report which subject got which variant. Off by default, because it carries end-user ids |
| `allowInsecureHttp` | send the credential over plain HTTP to a host that is not this machine |

## What the SDK sends back to Ropia

Counts, not evaluations: how often each flag was checked, what it answered and
how long it took. That is all, and it carries nothing about who. No attribute
value, no key from your context, no user id and no target id leaves the
process.

There are two things you can add to it, and both are yours to turn on.

Turning on `reportAttributeNames` also sends the names and types of the
attributes your contexts carry, never their values, so the console can tell
you a rule is matching on something nothing sends. It is off by default
because a key in your context is a name to the code that wrote it and an
identifier to anything that reads it: `['members' => ['alice@example.com' =>
true]]` is an ordinary shape, and that key is a person. Nothing can tell the
two apart, so this is yours to turn on once you know your own keys are not
your users.

Turning on `recordExperimentAssignments` also sends which subject received
which variant. That carries the id the experiment assigns by, which identifies
your end users, so it is off until you say otherwise.

Each record says which run of the experiment it belongs to. A report can be
held for up to a day when Ropia cannot be reached, and by then you may have
stopped one experiment on that flag and started another. The run it names is
the run it is counted in, so a late report never lands in the wrong
experiment's results.

Every worker adds what it counted to a file beside the ruleset, and whichever
process is due sends the lot as one report. A pool of fifty therefore reports
once rather than fifty times, with counts that add up across all of them.

Who sends it depends on what you run:

- `bin/ropia-sync`, when you run it. This is the best place for it: that
  process is not answering anybody's request.
- Otherwise, a PHP-FPM worker as its request ends. It hands the reply to the
  caller first, with `fastcgi_finish_request()`, so nobody waits for a report.
- On any other web server interface, such as mod_php, a worker sends at the
  end of a request too, but PHP has not handed the response over yet, so that
  one request does wait for the report. It is roughly one request in every
  five minutes. Call `$ropia->flush()` yourself after you have responded, or
  run the sync command, to take it off the request altogether.

`flush()` sends what has been counted straight away, wherever you call it. A
command that does a piece of work and exits should call it, or `close()`,
before it stops.

Set `reportUsage: false` to count and send nothing at all.

### Upgrading from an earlier version of this SDK

Each version of the SDK pools its counts in a file of its own, and never
reads another version's. During a rolling deploy the old workers keep
flushing what they counted for as long as they are running, and the new ones
count into their own file from the start.

That means nothing is counted twice while both are running, which is what
would happen if the new workers also sent the old pool: the two would offer
the same evaluations under different report ids, and Ropia counts a report
once, not an evaluation once.

It also means that whatever the old workers had counted but not yet sent
stays in their shared file and is never sent, once the last of them stops.
That file is shared by the whole old fleet, so what is left in it is however
much they had counted since their last successful report — not one worker's
and not a fixed span of time. How much that is depends on how busy they were
and how long it had been.

That is the price of never counting anything twice, and it is paid once, at
the upgrade.

A report says which ruleset version produced its counts, and that is read as
each evaluation is counted rather than when the report is sent. When the rules
change under a running process the window ends there, so counts from before
and after a change are never reported as one. Under PHP-FPM the shared pool
every worker counts into keeps them apart the same way, and sends one report
per version.

## Working on the SDK itself

These files are in the repository. They are left out of the package Composer
installs, which carries the SDK and nothing else.

```sh
php tests/run.php
```

That runs the SDK conformance suite — the same documents and contexts every
Ropia SDK is measured against — along with the SDK's own checks. `e2e/run.php` runs the SDK
against a Ropia on this machine, and `e2e/shared.php` checks that a web process
reads what `bin/ropia-sync` wrote without reaching Ropia at all.

## License

MIT. The full text is in [LICENSE](LICENSE).
