# Ropia PHP SDK Workflow

The build standard for `ropia/php`, and the gate every file passes before it is
committed.

`ropia-be/docs/SDK_API.md` is the contract every Ropia SDK follows, whatever
the language, and says what the public API is called. `sdk-conformance/`
says what it must answer. This document says what a file must be true of to
earn its commit.

## How this is used

Before a file is committed, read it against this document. Every rule, not the
ones that come to mind. A file that fails a rule is not committed until it
passes, or until the exception is listed below.

The gate is per file, not per change. A file you touched for one line is read
whole, because that is the moment its problems are cheapest to fix.

## 1. Structure

**One job per file.** A file does one thing and its name says which. If you
cannot name it without "and", "utils", "helpers" or "common", it is doing more
than one job.

**Split by concern, not by size.** Two files that must change together are one
concern and belong together. Cutting a file in half at line 200 to meet a
number makes the code worse, not better.

**No file over 200 lines.** Past that, a file is almost always holding more
than one job. Treat it as a defect to be fixed, not a limit to squeeze under.

**Names say exactly what is inside.** A reader should know what a file, class
or method contains before opening it. Precision beats brevity.

Record exceptions here. Keep the reason out of the file itself.

**Deliberate exceptions**

- `src/Ropia.php` keeps the public calls and their help together so readers
  can find the whole API in one place. Keep the work behind those calls elsewhere.
- The JSON files in `conformance/v1/` must match the backend byte for byte.
  Splitting a shared file here alone would break that check.
- `README.md` runs a little long. The reference material is in `docs/`, and
  what is left is what somebody integrating reads once, in order. Splitting
  that in two would hide half of it.

**Still to split**

Nothing. Every file is within the limit or listed above.

## 2. Documentation

Every public class, method and function has a PHPDoc block. So does every
private one that has a side effect, a non-obvious constraint, or a return
value whose meaning is not already in its type.

A constructor earns a block only when it does more than take the parameters
its class already documents: starting work, refusing an argument, or applying
a default worth knowing. Assigning properties does not.

A PHPDoc block says what the signature cannot:

- what it throws, and when;
- what it keeps or changes between calls;
- what the return value means, when the type does not say;
- the unit, the bound, or the condition a number carries.

Do not repeat a type PHP already declares. Write `@param int $count How many
to keep.`, never `@param int $count The count as an integer.` Do write
`@param array<string, mixed>` and `@return list<string>`, which PHP cannot
express and a reader needs.

A block on anything an application touches is customer-facing writing. It is
what someone sees in an editor while deciding whether to use Ropia. Notes to
ourselves stay out of it: how a file is organised, an exception to a rule
here, or anything left to do belongs in a `//` comment.

Nothing at the top of a file talks about the file: its length, how it is
organised, or why it is an exception.

## 3. Comments

Delete the comment, then ask whether the code still defends itself. If a
competent reader could now remove or simplify that line without knowing they
had broken something, the comment is load-bearing. If the code already says
it, the comment is a second copy that will rot.

Keep a comment for what is invisible at the line it sits above:

- a runtime behaviour you cannot see locally;
- a way the code loses or corrupts data if changed;
- a timing or ordering constraint imposed from outside;
- a deliberate tradeoff, with the condition that would reverse it.

**No comment over two lines.** Not a style preference: a fact that needs more
than two is either several facts, where one of them is the one that matters,
or it belongs in the PHPDoc block of the thing it describes. A comment sitting
on a single property or argument is one line or none. PHPDoc blocks are not
comments for this purpose; `//` runs inside a method body are.

Earns its place, because the rule it states is not in the code and getting it
wrong costs a customer their plan allowance:

```php
// From the credential, so an application and the sync command beside it find
// the same files without being told their names.
$name = substr(hash('sha256', $this->clientId), 0, 32);
```

Does not, because the line below says it:

```php
// Write the snapshot to the store.
$store->write($snapshot);
```

## 4. Nothing an application does may be made worse by this SDK

An SDK is a guest in somebody else's process. It may not raise where they did
not ask a question, it may not hang, and it may not slow a request down.

- Evaluation never reaches the network and never raises. It reads what is
  already in memory.
- Every request carries a timeout. The one exception is a held stream, which
  watches for silence instead.
- Telemetry never fails an application. A report that cannot be sent is not
  sent.
- A failure is remembered, not thrown: `status()->lastError`.
- A PHP warning counts as a failure. The test suite turns one into a failed
  check, because a warning in a customer's log is a defect even when the
  answer was right.

## 5. Use the platform

PHP 8.2 or newer, and nothing else. This package has no dependencies, and
should not gain one: an SDK that drags in a HTTP client is an SDK that argues
with the application's own.

- `strtolower` is ASCII-only and locale-independent from PHP 8.2. That is why
  the package requires it.
- `flock` for anything two workers can touch at once, and `rename` to replace
  a file, because a reader must never see half of one.
- `unserialize` is always given `['allowed_classes' => false]`.
- `hrtime` for measuring, never `microtime`, which the clock can move.
- Readonly properties and enums where they fit. Nothing is `public` that an
  application has no business touching.

PHP_CodeSniffer checks PSR-12. `composer cs` reports problems without editing
files. Read the changes from `composer cs:fix` before keeping them.
The directory scan skips the extensionless script. Until it includes that file,
run `vendor/bin/phpcs bin/ropia-sync` separately.

`phpcs.xml.dist` allows 160 characters per line for long types and messages.
Tests have no width limit so an example can fit on one line. Section 1 still
applies to test files. Scripts in `bin/`, `e2e/` and `tests/run.php` may run
code when loaded because they start the program.

Prettier could change the shared JSON without changing any test result.
`.prettierignore` holds the whole repository for that reason, and
`.editorconfig` records the settings the source already follows: four spaces
in PHP, two in JSON, LF, a final newline.

## 6. Verification

Run the checks for what could break.

- any source change: `composer check`, which is `composer cs` then the suite;
- style alone, or a file you only moved through: `composer cs`;
- behaviour that crosses the wire: `php e2e/run.php` against a Ropia on this
  machine;
- a change to how workers share the ruleset: `php e2e/shared.php` with
  `bin/ropia-sync` running;
- a change to evaluation: the conformance suite, and where it is silent, a
  comparison against `@ropia/node` answering the same questions about the same
  ruleset.

State what was run and what was not. An unrun gate named plainly is fine; an
unrun gate left unmentioned is not.

## Definition of done

A file earns its commit when all of these hold.

- it does one job, named accurately, within the line limit or listed as an exception above;
- every method that needs a PHPDoc block has one, and each says something the
  signature cannot;
- every comment left in it would be missed if deleted;
- nothing in it can raise, hang or wait without a bound in an application that
  did not ask it a question;
- it adds no dependency;
- `composer cs` is silent on it, or the ruleset says why it is not;
- the checks that could fail for it have been run, and the ones that were not
  run are named.
