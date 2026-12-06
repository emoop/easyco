<?php

namespace Tests\Support;

use EasyCo\Modules\LicenceVerifier;

/** Licence keys for tests: a key pair generated at run time with sodium. Nothing here is a real key and nothing secret is ever written to disk. */
trait MakesLicenceKeys
{
    /** @var array<string, string> kid => secret key (raw) */
    private array $secrets = [];

    /** @var array<string, string> kid => base64 public key */
    private array $publics = [];

    protected function newKeyPair(string $kid = 'test-1'): void
    {
        $pair = sodium_crypto_sign_keypair();
        $this->secrets[$kid] = sodium_crypto_sign_secretkey($pair);
        $this->publics[$kid] = base64_encode(sodium_crypto_sign_publickey($pair));
    }

    protected function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** @param array<string, mixed> $override fields of the payload; a null value removes the field */
    protected function payload(array $override = []): array
    {
        $payload = array_merge([
            'v' => 1, 'kid' => 'test-1', 'lic' => '01TESTLICENCE', 'module' => 'fake-module', 'edition' => 'standard',
            'domains' => ['shop.example.bg'], 'iat' => '2026-01-01', 'updates_until' => '2027-01-01',
        ], $override);

        return array_filter($payload, static fn ($v): bool => $v !== null);
    }

    /** A correctly signed key text for $payload, signed with the secret of $signWith (default: the payload's kid). */
    protected function key(array $override = [], ?string $signWith = null): string
    {
        $payload = $this->payload($override);
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $secret = $this->secrets[$signWith ?? (string) ($payload['kid'] ?? 'test-1')] ?? $this->secrets['test-1'];

        return $this->b64url($json).'.'.$this->b64url(sodium_crypto_sign_detached($json, $secret));
    }

    protected function verifier(string $host = 'shop.example.bg', ?array $publics = null): LicenceVerifier
    {
        return new LicenceVerifier($publics ?? $this->publics, $host);
    }
}
