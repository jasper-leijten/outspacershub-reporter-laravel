<?php

namespace Outspacers\HubReporter\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Outspacers\HubReporter\Signature;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Lets a request through only when it is signed with the configured secret, its timestamp is
 * within 300 s of now and its nonce is unused. Every rejection is a 401 with an empty body;
 * without a secret the route answers 404 as if it did not exist, and when the nonce store fails, 503.
 */
class VerifySignature
{
    public const WINDOW_SECONDS = 300;

    /**
     * A request is valid from timestamp - 300 up to and including timestamp + 300, so its nonce is kept
     * for that whole window. The extra second covers the inclusive end: cache stores treat an entry as
     * expired once `now >= expiry`.
     */
    public const NONCE_TTL_SECONDS = 2 * self::WINDOW_SECONDS + 1;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('outspacershub.secret');
        if (! is_string($secret) || $secret === '') {
            return self::empty(404);
        }

        $timestamp = $request->headers->get('X-OH-Timestamp');
        $nonce = $request->headers->get('X-OH-Nonce');
        $signature = $request->headers->get('X-OH-Signature');
        if (! is_string($timestamp) || ! preg_match('/^\d{1,12}\z/', $timestamp)
            || ! is_string($nonce) || ! preg_match('/^[A-Za-z0-9_-]{1,128}\z/', $nonce)
            || ! is_string($signature) || ! preg_match('/^[0-9a-f]{64}\z/', $signature)) {
            return self::empty(401);
        }

        if (abs(now()->getTimestamp() - (int) $timestamp) > self::WINDOW_SECONDS) {
            return self::empty(401);
        }

        $body = in_array($request->getMethod(), ['GET', 'HEAD'], true) ? '' : $request->getContent();
        $expected = Signature::sign($secret, Signature::canonical($request->getMethod(), $request->getRequestUri(), $timestamp, $nonce, $body));
        if (! hash_equals($expected, $signature)) {
            return self::empty(401);
        }

        // Recorded only after the signature verified, so nobody without the secret can fill the cache
        // or burn the nonce of a request still on its way. A failing cache store (Redis down, say)
        // answers an empty 503: rendering its exception could show connection details on a debug page.
        try {
            $fresh = Cache::add("outspacershub:nonce:{$nonce}", 1, self::NONCE_TTL_SECONDS);
        } catch (Throwable) {
            return self::empty(503);
        }
        if (! $fresh) {
            return self::empty(401);
        }

        return $next($request);
    }

    private static function empty(int $status): Response
    {
        return response('', $status, ['Cache-Control' => 'no-store']);
    }
}
