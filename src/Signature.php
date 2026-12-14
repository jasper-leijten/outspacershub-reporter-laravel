<?php

namespace Outspacers\HubReporter;

/**
 * HMAC-SHA256 request signing of the OutspacersHub report protocol.
 *
 * Must stay byte-for-byte compatible with the Hub's signing.ts. Kept free of Laravel and other
 * dependencies, and in PHP 8.0 syntax, because the Hub's signing.test.ts requires this file on its
 * own to check it against the shared signing vectors.
 */
final class Signature
{
    /** `METHOD\npath?query\ntimestamp\nnonce\nsha256hex(body)` */
    public static function canonical(string $method, string $pathAndQuery, string $timestamp, string $nonce, string $body): string
    {
        return implode("\n", [strtoupper($method), $pathAndQuery, $timestamp, $nonce, hash('sha256', $body)]);
    }

    /** Lowercase hex HMAC-SHA256 of the canonical string. */
    public static function sign(string $secret, string $canonical): string
    {
        return hash_hmac('sha256', $canonical, $secret);
    }
}
