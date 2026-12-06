<?php

namespace EasyCo\Modules;

/**
 * A licence key, parsed: `payload.signature`, both base64url. The payload is JSON with exactly the fields of paid-modules-design.md §3.1 (unknown extra
 * fields are ignored). parse() NEVER throws: any problem is null. The class keeps the exact payload bytes (the signature is over them) and never exposes
 * the key text again.
 */
final readonly class LicenceKey
{
    public const EDITIONS = ['standard', 'internal', 'dev'];

    /** @param list<string> $domains */
    private function __construct(
        public string $payloadBytes,
        public string $signature,
        public string $kid,
        public string $lic,
        public string $module,
        public string $edition,
        public array $domains,
        public string $issuedOn,
        public string $updatesUntil,
    ) {}

    public static function parse(string $text): ?self
    {
        $parts = explode('.', trim($text));
        if (count($parts) !== 2) {
            return null;
        }

        $payload = self::base64url($parts[0]);
        $signature = self::base64url($parts[1]);
        if ($payload === null || $signature === null || strlen($signature) !== 64) {
            return null;
        }

        $data = json_decode($payload, true);
        if (! is_array($data) || array_is_list($data)) {
            return null;
        }

        foreach (['kid', 'lic', 'module', 'edition', 'iat', 'updates_until'] as $field) {
            if (! isset($data[$field]) || ! is_string($data[$field]) || $data[$field] === '') {
                return null;
            }
        }

        $domains = $data['domains'] ?? null;
        if (($data['v'] ?? null) !== 1 || ! is_array($domains) || $domains === [] || ! array_is_list($domains)) {
            return null;
        }
        foreach ($domains as $domain) {
            if (! is_string($domain) || trim($domain) === '') {
                return null;
            }
        }

        if (! in_array($data['edition'], self::EDITIONS, true) || ! self::isDate($data['iat']) || ! self::isDate($data['updates_until'])) {
            return null;
        }

        return new self($payload, $signature, $data['kid'], $data['lic'], $data['module'], $data['edition'], array_values($domains), $data['iat'], $data['updates_until']);
    }

    /** Strict base64url (no padding needed, no other characters). */
    private static function base64url(string $text): ?string
    {
        if ($text === '' || preg_match('/^[A-Za-z0-9_-]+$/', $text) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr($text, '-_', '+/'), true);

        return $decoded === false || $decoded === '' ? null : $decoded;
    }

    public static function isDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }
}
