<?php

declare(strict_types=1);

namespace FusionStack\Laravel\Webhooks;

/**
 * Signs webhook bodies with HMAC-SHA256, as `Webhook-Signature: t=<timestamp>,v1=<signature>`,
 * where the signature covers `<timestamp>.<body>`. Receivers check it with verify():
 *
 *     if (! Signer::verify($request->getContent(), $request->header('Webhook-Signature'), $secret)) {
 *         abort(400);
 *     }
 */
final class Signer
{
    public const string HEADER = 'Webhook-Signature';

    public static function sign(string $body, string $secret, int $timestamp): string
    {
        return "t={$timestamp},v1=".self::hash($body, $secret, $timestamp);
    }

    /**
     * The header is a valid signature of the body with the secret, made within $tolerance
     * seconds of now. Any of several v1 signatures may match, so a sender can sign with an old
     * and a new secret while receivers switch.
     */
    public static function verify(string $body, ?string $header, string $secret, int $tolerance = 300, ?int $now = null): bool
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header ?? '') as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || abs(($now ?? time()) - $timestamp) > $tolerance) {
            return false;
        }

        $expected = self::hash($body, $secret, $timestamp);

        return array_any($signatures, fn (string $signature): bool => hash_equals($expected, $signature));
    }

    private static function hash(string $body, string $secret, int $timestamp): string
    {
        return hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
    }
}
