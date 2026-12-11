<?php

namespace EasyCo\Account\Security;

/**
 * ACC-1: the signed, expiring parameters of an account link (verify, confirm a new email): `id`, `expires` (unix seconds), optional `token`, and `signature` =
 * HMAC-SHA256 over purpose|id|expires|token with a key derived from APP_KEY. The storefront page forwards them as they are to the API, which checks them here;
 * the link is therefore not tied to one URL path (Laravel's own signed URLs sign the full URL of ONE route). The purpose is part of the signature: a verify link
 * is not a valid email-change link.
 *
 * SEC-5a: a link that acts on an ACCOUNT is also bound to that account's state: the caller passes `$state` = accountState(password hash, email) of the account when it
 * makes the link and again when it checks it. The state is part of the signed message but NEVER a parameter of the link (neither the hash nor the fingerprint ends up in
 * a URL or a mail), so a link made before the password or the email changed no longer verifies. An empty state signs exactly what was signed before SEC-5a (the
 * privacy-confirmation links, which act on a request row, not an account, are unchanged).
 */
final class SignedLink
{
    /** @return array{id: string, expires: int, signature: string, token?: string} */
    public static function params(string $purpose, string $id, int $ttlSeconds, ?string $token = null, string $state = ''): array
    {
        $expires = self::now() + $ttlSeconds;
        $params = ['id' => $id, 'expires' => $expires, 'signature' => self::sign($purpose, $id, $expires, $token ?? '', $state)];

        return $token === null ? $params : $params + ['token' => $token];
    }

    /**
     * ACC-4e-1: the same parameters with an EXACT expiry (unix seconds) instead of a lifetime from now: a link that must never outlive the record it belongs to
     * (a resent privacy-confirmation link ends when its request ends). `params()` is unchanged.
     *
     * @return array{id: string, expires: int, signature: string, token?: string}
     */
    public static function paramsUntil(string $purpose, string $id, int $expires, ?string $token = null, string $state = ''): array
    {
        $params = ['id' => $id, 'expires' => $expires, 'signature' => self::sign($purpose, $id, $expires, $token ?? '', $state)];

        return $token === null ? $params : $params + ['token' => $token];
    }

    public static function valid(string $purpose, string $id, mixed $expires, mixed $signature, string $token = '', string $state = ''): bool
    {
        if (! is_string($signature) || ! (is_int($expires) || (is_string($expires) && ctype_digit($expires)))) {
            return false;
        }

        return (int) $expires >= self::now() && hash_equals(self::sign($purpose, $id, (int) $expires, $token, $state), $signature);
    }

    /**
     * SEC-5a: the fingerprint of an account's state for `$state`: it changes when the password (a new hash) or the email changes. Only ever an input of the HMAC.
     */
    public static function accountState(string $passwordHash, string $email): string
    {
        return hash('sha256', 'account-state|'.$passwordHash."\n".$email);
    }

    /** the app's clock (Carbon), so a test can travel in time */
    private static function now(): int
    {
        return \Illuminate\Support\Carbon::now()->getTimestamp();
    }

    private static function sign(string $purpose, string $id, int $expires, string $token, string $state = ''): string
    {
        $message = $purpose.'|'.$id.'|'.$expires.'|'.$token.($state === '' ? '' : '|state:'.$state);

        return hash_hmac('sha256', $message, hash('sha256', 'account-link|'.(string) config('app.key'), true));
    }
}
