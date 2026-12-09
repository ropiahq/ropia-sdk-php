# How changes reach your app

How the PHP SDK keeps its ruleset current, and the two ways to make a change
arrive in under a second. The short version is in the
[README](../README.md#how-changes-reach-your-app).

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
