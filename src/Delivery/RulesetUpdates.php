<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Ruleset\Document;
use Ropia\Ruleset\Patch;
use Ropia\Ruleset\RulesetError;

final class RulesetUpdates
{
    public function __construct(
        private readonly SharedRuleset $shared,
        private readonly RulesetCheck $check,
        private readonly StreamBinding $binding,
        private readonly Published $published,
        private readonly Poll $poll,
    ) {
    }

    /**
     * Takes into use the ruleset Ropia says is published, falling back to
     * asking Ropia itself.
     *
     * @param string|null $url Where Ropia said it is, when it said.
     * @throws RopiaError When what was held differed from what was published.
     */
    public function publishedAt(?string $url): void
    {
        if ($url !== null) {
            $published = null;
            try {
                $published = $this->published->document($url);
            } catch (RopiaError) {
                // Published where Ropia said, but not readable from there.
                // Ropia itself always has it.
            }
            if ($published !== null) {
                // Outside the catch above: taking it into use can say
                // RULESET_DIVERGED, which is not a failed download.
                $this->adopt($published);

                return;
            }
        }
        // An acquisition, not a verification: it says which environment this
        // is, so a check that is due stays due.
        $this->adopt($this->poll->refresh()->document, verified: false);
    }

    /** @return int|null Zero to reopen the stream. */
    public function patch(string $data): ?int
    {
        try {
            $patch = Patch::parse($data);
        } catch (RulesetError) {
            return 0;
        }
        $held = $this->shared->current();
        if ($held !== null && $patch['version'] <= $held->version()) {
            return null;
        }
        if ($held === null || $patch['base'] !== $held->version()) {
            return 0;
        }
        try {
            $patched = Patch::applyTo($held->document, $patch);
        } catch (RulesetError) {
            // Not a reason to stop: what is held still answers and the stream
            // reopens. Left to escape, this ends the sync process.

            return 0;
        }
        $this->shared->take($patched, whole: false);
        $this->check->patchTaken();

        return null;
    }

    /** Notes that the stream has nothing else waiting. */
    public function quiet(): void
    {
        $this->check->quiet();
    }

    /**
     * Checks what is held against the published ruleset, if one is owed and
     * the caller has time to spend on it.
     *
     * @throws RopiaError When what is held differed from what was published.
     */
    public function proveIfDue(float $seconds): void
    {
        $this->check->ifDue($seconds, $this->shared, $this->install(...));
    }

    /**
     * Takes a whole ruleset and, when it became the rules in use, starts the
     * count towards the next proof again. One ignored for being older proves
     * nothing about the rules that are answering.
     *
     * @param array<string, mixed> $document
     * @throws RopiaError When what was held differed from what was published.
     */
    public function adopt(array $document, bool $verified = true): void
    {
        try {
            $installed = $this->install($document);
        } catch (RopiaError $diverged) {
            $this->check->proved();

            throw $diverged;
        }
        if ($installed && $verified) {
            $this->check->proved();
        }
    }

    /**
     * Takes a whole ruleset, which carries a checksum over its own text, and
     * says whether what is held now came from it.
     *
     * It reads what is held when it is called rather than being told, so a
     * ruleset fetched while patches kept arriving is judged against the rules
     * those patches left.
     *
     * @param array<string, mixed> $document
     * @return bool True when the rules in use are now this ruleset's; false
     * when it is older than what is held and so says nothing about them.
     * @throws RopiaError When what was held differed from what was published.
     */
    private function install(array $document): bool
    {
        $held = $this->shared->current();
        if ($held === null || StreamBinding::isAnotherEnvironment($document, $held) || $document['version'] > $held->version()) {
            $this->shared->take($document);

            return true;
        }
        if ($document['version'] < $held->version()) {
            return false;
        }
        if (Document::sameRules($held->document, $document)) {
            // The rules agree but the headers need not, and keeping a patched
            // checksum makes the next legitimate patch fail its base check.
            $this->shared->replace($document);

            return true;
        }
        // The same version holding different rules: only a patch does that,
        // and the published ruleset is the one everybody agrees on.
        if (!$this->shared->replace($document)) {
            // A peer installed something newer meanwhile, which supersedes the
            // difference: saying it "has been replaced" would be untrue.
            return true;
        }

        throw new RopiaError(
            'RULESET_DIVERGED',
            'What this process held as ruleset version ' . $held->version()
            . ' is not what Ropia published. It has been replaced.',
        );
    }

    /**
     * @return int|null Zero to open a fresh stream when the credential now
     * reads another environment, whose versions start again from one.
     * @throws RopiaError When the credential is no longer valid at all.
     */
    public function revoked(string $reason): ?int
    {
        if ($reason !== 'environment-changed') {
            throw new RopiaError('CREDENTIAL_REVOKED', "This credential is no longer valid ($reason).", fatal: true);
        }
        $this->shared->forget();
        $this->binding->movedAway();

        return 0;
    }
}
