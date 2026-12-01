<?php

declare(strict_types=1);

namespace Ropia;

/**
 * Whether an address may be used at all. The same rule governs the `baseUrl`
 * an application passes and any download address Ropia names, so that Ropia
 * cannot move a process onto plain HTTP.
 */
final class Address
{
    /**
     * @param string $url The address to judge.
     * @param bool $allowInsecureHttp Whether the application said plain HTTP
     * to another machine is acceptable.
     * @return bool True for https always, and for plain http only to this
     * machine or where the application allowed it.
     */
    public static function allowed(string $url, bool $allowInsecureHttp): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if ($scheme === 'https') {
            return true;
        }
        if ($scheme !== 'http') {
            return false;
        }
        $host = parse_url($url, PHP_URL_HOST);

        return $allowInsecureHttp || (is_string($host) && self::isThisMachine($host));
    }

    /**
     * Whether a host name is this machine. Plain HTTP is allowed here without
     * asking, so this decides where a credential may travel unencrypted.
     */
    private static function isThisMachine(string $host): bool
    {
        return $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '[::1]'
            || $host === '::1'
            || str_ends_with($host, '.localhost');
    }
}
