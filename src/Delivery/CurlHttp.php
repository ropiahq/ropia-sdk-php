<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use CurlHandle;
use Ropia\RopiaError;

/** Requests made with curl, which every PHP installation that can reach Ropia already has. */
final class CurlHttp implements Http
{
    public function get(string $url, array $headers, int $timeoutMs): Reply
    {
        return $this->send($url, $headers, $timeoutMs, null);
    }

    public function post(string $url, array $headers, string $body, int $timeoutMs): Reply
    {
        return $this->send($url, $headers, $timeoutMs, $body);
    }

    public function stream(string $url, array $headers, int $connectTimeoutMs): EventStream
    {
        return new CurlEventStream($url, $headers, $connectTimeoutMs);
    }

    private function send(string $url, array $headers, int $timeoutMs, ?string $body): Reply
    {
        $received = [];
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => self::lines($headers),
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, 10_000),
            // A redirect would carry the credential somewhere Ropia did not name.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ACCEPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$received): int {
                $at = strpos($line, ':');
                if ($at !== false) {
                    $received[strtolower(substr($line, 0, $at))] = trim(substr($line, $at + 1));
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $answered = curl_exec($curl);
        $failure = curl_error($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if (!is_string($answered)) {
            throw new RopiaError('NETWORK', 'Ropia could not be reached: ' . ($failure === '' ? 'the request did not complete' : $failure) . '.');
        }

        return new Reply($status, $answered, $received);
    }

    /**
     * @param array<string, string> $headers
     * @return list<string> Them as curl wants them.
     */
    private static function lines(array $headers): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return $lines;
    }
}
