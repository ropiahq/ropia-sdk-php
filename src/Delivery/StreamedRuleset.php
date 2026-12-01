<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Ruleset\Document;
use Ropia\Ruleset\Patch;
use Ropia\Ruleset\RulesetError;
use Ropia\Settings;

/**
 * The ruleset a stream keeps current: what each message down the stream means,
 * and what it does to the copy every worker reads.
 */
final class StreamedRuleset
{
    private ?Snapshot $held = null;

    /** Whether the next stream may carry on from the version held. */
    private bool $resume = true;

    /** Heartbeats in a row that named a version newer than the one held. */
    private int $behind = 0;

    public function __construct(
        private readonly Settings $settings,
        private readonly Published $published,
        private readonly Poll $poll,
    ) {
    }

    /** What is answering evaluations, from this stream or from the store before it opened. */
    public function held(): ?Snapshot
    {
        return $this->held ??= $this->settings->store->read();
    }

    /**
     * What to tell Ropia this process already holds, so it can send only what
     * has changed since.
     *
     * @return string|null Null when the stream must start from a whole
     * document. Asking resets that, because the request is being made now.
     */
    public function lastEventId(): ?string
    {
        $resume = $this->resume;
        $this->resume = true;
        $this->behind = 0;

        return $resume ? ((string) $this->held()?->version() ?: null) : null;
    }

    /**
     * Acts on one message.
     *
     * @return int|null How long to wait before opening the stream again, when
     * this message means it should be. Null while it may stay open.
     * @throws RopiaError If the ruleset cannot be read, or the credential is
     * no longer valid.
     */
    public function apply(ServerEvent $event): ?int
    {
        switch ($event->event) {
            case 'ruleset':
                $this->take($this->read($event->data));

                return null;
            case 'ruleset-available':
                $url = $event->payload()['url'] ?? null;
                $this->take(is_string($url) ? $this->download($url) : $this->poll->refresh($this->held())->document);

                return null;
            case 'ruleset-current':
                $this->settings->store->confirm();

                return null;
            case 'ruleset-patch':
                return $this->patch($event->data);
            case 'heartbeat':
                return $this->heartbeat($event->payload()['version'] ?? 0);
            case 'credential-revoked':
                return $this->revoked((string) ($event->payload()['reason'] ?? 'revoked'));
            case 'reconnect':
                $after = $event->payload()['afterMs'] ?? 0;

                return is_int($after) && $after >= 0 && $after <= 60_000 ? $after : 0;
        }

        return null;
    }

    /**
     * Notices that Ropia keeps naming a version this process has not been
     * sent.
     *
     * @return int|null Zero to open a fresh stream, once it has happened twice
     * in a row, which rules out a ruleset that is merely on its way.
     */
    private function heartbeat(mixed $named): ?int
    {
        if (!is_int($named) || $named <= ($this->held()?->version() ?? 0)) {
            $this->behind = 0;
            // Ropia naming the version this process holds is proof it is still
            // the newest, which is what keeps the workers beside it from polling.
            $this->settings->store->confirm();

            return null;
        }
        $this->behind++;
        if ($this->behind < 2) {
            return null;
        }
        $this->resume = false;

        return 0;
    }

    /**
     * Applies a patch, or asks for a whole document when it cannot be.
     *
     * @return int|null Zero to reopen the stream when the patch is onto a
     * version this process does not hold.
     */
    private function patch(string $data): ?int
    {
        try {
            $patch = Patch::parse($data);
        } catch (RulesetError) {
            $this->resume = false;

            return 0;
        }
        $held = $this->held();
        if ($held !== null && $patch['version'] <= $held->version()) {
            return null;
        }
        if ($held === null || $patch['base'] !== $held->version()) {
            $this->resume = false;

            return 0;
        }
        $this->take(Patch::applyTo($held->document, $patch));

        return null;
    }

    /**
     * @return int|null Zero to open a fresh stream when the credential now
     * reads another environment, whose versions start again from one.
     * @throws RopiaError When the credential is no longer valid at all.
     */
    private function revoked(string $reason): ?int
    {
        if ($reason !== 'environment-changed') {
            throw new RopiaError('CREDENTIAL_REVOKED', "This credential is no longer valid ($reason).", fatal: true);
        }
        $this->held = null;
        $this->resume = false;

        return 0;
    }

    /**
     * @return array<string, mixed>
     * @throws RopiaError If the ruleset cannot be read or is not the content
     * its checksum was taken over.
     */
    private function read(string $text): array
    {
        try {
            return Document::parse($text);
        } catch (RulesetError $refusal) {
            // The next stream starts from a whole document rather than a patch
            // onto a version this process never managed to hold.
            $this->resume = false;

            throw new RopiaError('RULESET_REJECTED', $refusal->getMessage(), cause: $refusal);
        }
    }

    /**
     * @return array<string, mixed>
     * @throws RopiaError If neither the published copy nor Ropia itself answers.
     */
    private function download(string $url): array
    {
        try {
            return $this->published->document($url);
        } catch (RopiaError) {
            return $this->poll->refresh($this->held())->document;
        }
    }

    /**
     * Takes a document into use and writes it where every worker reads.
     *
     * @param array<string, mixed> $document
     */
    private function take(array $document): void
    {
        $held = $this->held();
        if ($held !== null && $document['version'] <= $held->version()) {
            return;
        }
        $this->held = new Snapshot($document, microtime(true), $held?->pointerUrl);
        $this->settings->store->write($this->held);
    }
}
