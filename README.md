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
    clientId: getenv('ROPIA_CLIENT_ID'),
    clientSecret: getenv('ROPIA_CLIENT_SECRET'),
    app: new App(name: 'harbour-api'),
));

$ropia->connect();
```

`connect()` returns whether a ruleset is held. It never raises: your
application starts whether or not Ropia is reachable.

Both credentials come from an SDK credential in the Ropia console. The
credential decides which environment this process reads.

In Symfony, write `$_ENV['ROPIA_CLIENT_ID']` instead of
`getenv('ROPIA_CLIENT_ID')`, because its `.env` values are only found there.

## Ask it wherever your app decides something

```php
if ($ropia->isOn('harbour-map', ['userId' => $user->id, 'country' => 'GB'])) {
    // the new map
}

$pageSize = $ropia->config('checkout-page-size', 20, $context);

if (!$ropia->isAllowed('tide-charts', $context)) {
    return $this->upgradePrompt();
}

if ($ropia->isKilled('ks_ferry_booking')) {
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
| `isAllowed($key, $context, $denyUnlessCheckedWithinMs)` | whether this context may use the entitlement | denied |
| `isKilled($key, $blockUnlessCheckedWithinMs)` | whether the guarded path is blocked | not blocked, or blocked where that limit is given |
| `maintenance()` | whether to refuse requests, and what to answer with | does not refuse |

The first four each have a twin that also tells you what decided the answer:
`isOnDetail`, `configDetail`, `isAllowedDetail`, `isKilledDetail`.

`isKilled` answers `false` both for a switch that is off and for one it does
not know. For work you would rather stop than run by mistake, say how recently
Ropia must have been heard from:

```php
if ($ropia->isKilled('ks_payouts', blockUnlessCheckedWithinMs: 60_000)) {
    return $this->tryAgainLater();
}
```

That path runs only when Ropia has said, in the last minute, that the switch
exists and is off. [More about how the SDK knows](docs/offline.md#when-not-knowing-is-not-good-enough).

`isAllowed` has the same limit, for access that must stop when you take it away.
Without it, someone can still be allowed while your app cannot reach Ropia:

```php
if (!$ropia->isAllowed('exports', $context, denyUnlessCheckedWithinMs: 60_000)) {
    return $this->upgradePrompt();
}
```

It is then refused, with the reason `RULES_TOO_OLD`, unless Ropia said in the
last minute that these are the newest rules.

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
request. The ruleset is kept in a store shared by every worker, and one worker
refreshes it while the rest answer from the copy they already have. Call
`connect()` again whenever you want the newest ruleset: it reaches the network
only when the copy held is due a refresh.

To get changes in under a second, run `bin/ropia-sync` beside your application,
or hold the stream yourself in a process that lives. Both are in
[docs/delivery.md](docs/delivery.md).

## When Ropia cannot be reached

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
used, and the one already held keeps answering. A change sent on its own
cannot be checked the same way, so the SDK checks what those changes built
against the published ruleset when it can.
[docs/offline.md](docs/offline.md) says exactly when that happens and what it
does not promise.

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
| `environment` | `production`, `staging` or `development`, or the environment's slug or key. A credential for a different environment is then refused |
| `updates` | `poll` (the default here) or `stream` |
| `storeDirectory` | where the ruleset file is kept. Set it when `bin/ropia-sync` and your application do not share a temporary directory |
| `store` | where the ruleset lives between requests, if a file is not what you want |
| `pollIntervalMs` | how old the copy held may be before a request refreshes it. Default 30 s |
| `requestTimeoutMs` | how long any one request may take. Default 5 s |
| `reportUsage` | report how often each flag was checked. On by default |
| `reportAttributeNames` | also report the names and types of your context's attributes, never their values. Off by default, because a context key can itself be a person |
| `recordExperimentAssignments` | also report which subject got which variant, and who reached its goal. Off by default, because it carries end-user ids |
| `allowInsecureHttp` | send the credential over plain HTTP to a host that is not this machine |
| `deviceKey` | the public key an app on a user's device uses, from Device keys in the console. Pass it with `deviceSigningSecret` or not at all |
| `deviceSigningSecret` | the secret this server signs facts with, from the same device key. It never leaves your server |

Node and the browser SDK group these two as `device.key` and
`device.signingSecret`, because their options are one nested object. PHP takes
them flat, because its options are named arguments and a nested array would
lose the argument names. They are the same two values from the same place.

## What the SDK sends back to Ropia

Counts, not evaluations: how often each flag was checked, what it answered and
how long it took. That is all, and it carries nothing about who. No attribute
value, no key from your context, no user id and no target id leaves the
process.

Two things you can add to it are yours to turn on: `reportAttributeNames` and
`recordExperimentAssignments`. Set `reportUsage: false` to count and send
nothing at all. Who sends the report, what the two options carry, and what
happens to counts during an upgrade are in
[docs/telemetry.md](docs/telemetry.md).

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
