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

To get a change through in under a second — which is what a kill switch is
for — run the sync command beside your application:

```sh
php vendor/bin/ropia-sync
```

It holds the stream, writes each new version into the same shared store, and
your web requests pick it up without holding a connection of their own.

In a process that does live — a worker, a command, FrankenPHP in worker mode —
you can ask for the stream directly with `updates: 'stream'`. Asking for it
under PHP-FPM is refused when the client is built, rather than quietly turned
into polling: a customer who asked for streaming and silently got
thirty-second polling would find out from a kill switch that did not arrive.

Call `connect()` again whenever you want the newest ruleset. It reaches the
network only when the copy held is due a refresh, so a worker can call it at
the top of every job.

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

A ruleset that is not the content its checksum was taken over is never used,
and the one already held keeps answering.

## Where the ruleset is kept

By default, a file in the system temporary directory, readable only by the
user running PHP. Every worker in the pool shares it, and so does the sync
command.

Pass your own with `store:` if you would rather keep it elsewhere: implement
`Ropia\Delivery\Store`. `MemoryStore` is there for a process that lives and for
tests.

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
| `store` | where the ruleset lives between requests |
| `pollIntervalMs` | how old the copy held may be before a request refreshes it. Default 30 s |
| `requestTimeoutMs` | how long any one request may take. Default 5 s |
| `reportUsage` | report how often each flag was checked. On by default |
| `recordExperimentAssignments` | also report which subject got which variant. Off by default, because it carries end-user ids |
| `allowInsecureHttp` | send the credential over plain HTTP to a host that is not this machine |

## What the SDK sends back to Ropia

Counts, not evaluations: how often each flag was checked, how long it took, and
the names and types of the context attributes your rules use. Never a context
value, a user id or a target id.

Turning on `recordExperimentAssignments` also sends which subject received
which variant. That carries the id the experiment assigns by, which identifies
your end users, so it is off until you say otherwise.

## Not built yet

Reporting is not wired up in this release, and neither is `bin/ropia-sync`.
Until the sync command exists, `updates: 'stream'` works only in a process that
lives.

## Working on the SDK itself

```sh
php tests/run.php
```

That runs the SDK conformance suite — the same documents and contexts every
Ropia SDK is measured against — along with the SDK's own checks. `e2e/run.php`
runs the SDK against a Ropia on this machine.

## License

MIT.
