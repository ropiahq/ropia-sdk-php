<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\Address;
use Ropia\RopiaError;
use Ropia\Settings;

/**
 * Fetching from the address Ropia named rather than from Ropia itself.
 *
 * The credential is deliberately never sent here: a published ruleset is
 * served to anyone holding the URL, and a credential must not travel anywhere
 * Ropia points this process at.
 */
final class Published
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Http $http,
    ) {
    }

    /**
     * Reads the pointer that says which version is newest and where it is.
     *
     * @return array{version: int, url: string}
     * @throws RopiaError If the pointer cannot be reached or cannot be read.
     */
    public function pointer(string $url): array
    {
        $reply = $this->fetch($url);
        $pointer = $reply->json();
        $version = $pointer['version'] ?? null;
        $at = $pointer['url'] ?? null;
        if (!is_int($version) || !is_string($at)) {
            throw new RopiaError('PROTOCOL', 'The published list of rulesets could not be read.');
        }

        return ['version' => $version, 'url' => $at];
    }

    /**
     * Downloads one published version.
     *
     * @return array<string, mixed> The document, read and verified.
     * @throws RopiaError If it cannot be downloaded, or is not the content its
     * checksum was taken over.
     */
    public function document(string $url, ?int $timeoutMs = null): array
    {
        return Incoming::document($this->fetch($url, $timeoutMs)->body);
    }

    /**
     * @throws RopiaError With code `PROTOCOL` when the address is not one this
     * SDK may use, which stops Ropia moving a process onto plain HTTP, and
     * with `DOWNLOAD_FAILED` when it did not answer.
     */
    private function fetch(string $url, ?int $timeoutMs = null): Reply
    {
        if (!Address::allowed($url, $this->settings->allowInsecureHttp)) {
            throw new RopiaError('PROTOCOL', 'Ropia named a download address that is not https.');
        }
        $reply = $this->http->get(
            $url,
            ['Accept' => 'application/json'],
            min($timeoutMs ?? $this->settings->requestTimeoutMs, $this->settings->requestTimeoutMs),
        );
        if ($reply->status !== 200) {
            throw new RopiaError(
                'DOWNLOAD_FAILED',
                'The published ruleset answered ' . $reply->status . '.',
                status: $reply->status,
            );
        }

        return $reply;
    }
}
