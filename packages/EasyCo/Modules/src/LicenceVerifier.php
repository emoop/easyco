<?php

namespace EasyCo\Modules;

use Throwable;

/**
 * Checks a licence key OFFLINE (paid-modules-design.md §3.4): Ed25519 over the exact payload bytes (sodium), the public key chosen by `kid` from a list.
 * No network, no clock (the module's release date and the key's dates are compared, never «today»), no logging, no exception out of verify().
 */
final class LicenceVerifier
{
    /** @param array<string, string> $publicKeys kid => base64 (standard or url-safe) 32-byte Ed25519 public key */
    public function __construct(
        private readonly array $publicKeys,
        private readonly string $shopHost,
    ) {}

    public function shopHost(): string
    {
        return LicenceHost::normalise($this->shopHost);
    }

    public function verify(string $keyText, string $module, string $releasedOn): LicenceResult
    {
        try {
            return $this->check($keyText, $module, $releasedOn);
        } catch (Throwable) {
            return new LicenceResult(LicenceState::INVALID, 'the key could not be checked');
        }
    }

    private function check(string $keyText, string $module, string $releasedOn): LicenceResult
    {
        $key = LicenceKey::parse($keyText);
        if ($key === null) {
            return new LicenceResult(LicenceState::INVALID, 'the text is not a licence key');
        }

        $known = fn (LicenceState $state, string $detail): LicenceResult => new LicenceResult($state, $detail, $key->kid, $key->lic, $key->edition, $key->domains, $key->issuedOn, $key->updatesUntil);

        $public = $this->publicKey($key->kid);
        if ($public === null) {
            return $known(LicenceState::INVALID, 'unknown key id "'.$key->kid.'"');
        }

        if (! sodium_crypto_sign_verify_detached($key->signature, $key->payloadBytes, $public)) {
            return $known(LicenceState::INVALID, 'the signature does not match');
        }

        if ($key->module !== $module) {
            return $known(LicenceState::INVALID, 'the key is for the module "'.$key->module.'", not "'.$module.'"');
        }

        $host = $this->shopHost();

        if ($key->edition === 'dev' && ! LicenceHost::isNonPublic($host)) {
            return $known(LicenceState::DOMAIN_MISMATCH, 'a dev key works only on local hosts; this shop is on "'.$host.'"');
        }

        if (! LicenceHost::matches($host, $key->domains)) {
            return $known(LicenceState::DOMAIN_MISMATCH, 'this shop is on "'.$host.'"; the key is for '.implode(', ', $key->domains));
        }

        if (! LicenceKey::isDate($releasedOn)) {
            return $known(LicenceState::INVALID, 'the module release date is not a date');
        }

        if ($releasedOn > $key->updatesUntil) {
            return $known(LicenceState::EXPIRED_FOR_VERSION, 'this version was released on '.$releasedOn.', after the key\'s updates ended on '.$key->updatesUntil);
        }

        return $known(LicenceState::LICENSED, '');
    }

    private function publicKey(string $kid): ?string
    {
        $encoded = $this->publicKeys[$kid] ?? null;
        if (! is_string($encoded)) {
            return null;
        }

        $raw = base64_decode(strtr(trim($encoded), '-_', '+/'), true);

        return $raw !== false && strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $raw : null;
    }
}
