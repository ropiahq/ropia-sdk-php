<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use CurlHandle;
use CurlMultiHandle;

/**
 * A stream held open with curl's multi interface, which is what lets a read
 * come back empty-handed instead of blocking until Ropia says something.
 */
final class CurlEventStream implements EventStream
{
    private string $arrived = '';

    /** @var array<string, string> */
    private array $headers = [];

    private int $status = 0;

    private bool $running = true;

    private ?CurlHandle $curl;

    private ?CurlMultiHandle $multi;

    /** @param array<string, string> $headers Sent as given, including the credential. */
    public function __construct(string $url, array $headers, int $connectTimeoutMs)
    {
        $this->curl = curl_init();
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        curl_setopt_array($this->curl, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
            // No overall timeout: a stream is meant to stay open. The caller
            // watches for silence instead, and closes a stream that has gone quiet.
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => function (CurlHandle $handle, string $chunk): int {
                $this->arrived .= $chunk;

                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => function (CurlHandle $handle, string $line): int {
                $at = strpos($line, ':');
                if ($at !== false) {
                    $this->headers[strtolower(substr($line, 0, $at))] = trim(substr($line, $at + 1));
                }

                return strlen($line);
            },
        ]);
        $this->multi = curl_multi_init();
        curl_multi_add_handle($this->multi, $this->curl);
        $this->waitForTheAnswer($connectTimeoutMs / 1000);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function read(float $seconds): ?string
    {
        $until = microtime(true) + $seconds;
        do {
            $this->turn();
            if ($this->arrived !== '') {
                $bytes = $this->arrived;
                $this->arrived = '';

                return $bytes;
            }
            if (!$this->running) {
                return null;
            }
        } while ($this->rest($until));

        return '';
    }

    public function close(): void
    {
        if ($this->multi !== null && $this->curl !== null) {
            curl_multi_remove_handle($this->multi, $this->curl);
            curl_close($this->curl);
            curl_multi_close($this->multi);
        }
        $this->curl = null;
        $this->multi = null;
        $this->running = false;
    }

    /** Lets curl move whatever it can without waiting. */
    private function turn(): void
    {
        if ($this->multi === null) {
            $this->running = false;

            return;
        }
        $active = 0;
        do {
            $state = curl_multi_exec($this->multi, $active);
        } while ($state === CURLM_CALL_MULTI_PERFORM);
        $this->running = $active > 0;
        if ($this->curl !== null && $this->status === 0) {
            $this->status = (int) curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
        }
    }

    /**
     * Waits for something to happen on the connection.
     *
     * @return bool False once the moment to give up has passed.
     */
    private function rest(float $until): bool
    {
        if (microtime(true) >= $until) {
            return false;
        }
        $wait = min(0.25, $until - microtime(true));
        if ($this->multi !== null && curl_multi_select($this->multi, $wait) === -1) {
            // curl has nothing to watch yet, which it reports rather than waiting.
            usleep((int) ($wait * 1_000_000));
        }

        return true;
    }

    /** Runs the connection far enough to know what Ropia answered. */
    private function waitForTheAnswer(float $seconds): void
    {
        $until = microtime(true) + $seconds;
        do {
            $this->turn();
            if ($this->status !== 0 || !$this->running) {
                return;
            }
        } while ($this->rest($until));
    }
}
