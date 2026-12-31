# What the SDK sends back to Ropia

What is counted, what the two opt-in settings carry, which process sends the
report, and what happens to counts during an upgrade. The short version is in
the [README](../README.md#what-the-sdk-sends-back-to-ropia).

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

To see which variant did better, give the experiment a goal in the console,
such as `signed-up`, and say when somebody reaches it:

```php
$ropia->track('signed-up', ['sessionId' => $sessionId]);
```

Pass the same id you checked the flag with, or Ropia cannot tell it is the same
person. Someone who gets an account partway through has no `userId` before it,
so split that experiment by session and keep the `sessionId` in a cookie.
`track` sends the id of everyone who reaches the goal while the experiment
runs. Ropia deletes those it never saw get a variant after two days, and the
rest 90 days after the experiment ends.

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
count into their own file from the start. Restart `bin/ropia-sync` as part of
the upgrade: one still running the old version sends only the old file. Once
nothing runs 0.2.0, you can delete the files ending `.counts2` and
`.counts2.lock` beside the ruleset. They can hold your users' ids.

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
