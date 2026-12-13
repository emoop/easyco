<?php

namespace App\Mail\Check;

/** What one transport's read-only check found. `failure` (a lang key) blocks the save; the rest feeds the checklist. */
final class TransportVerification
{
    /**
     * @param array<string, string> $params
     * @param bool|null             $senderVerified null = the provider does not say (SMTP), or could not be asked ($senderNote says why)
     * @param list<array{selector: string, record: string}> $dkim the DKIM records the provider itself asks for
     */
    private function __construct(
        public readonly ?string $failure,
        public readonly array $params = [],
        public readonly ?bool $senderVerified = null,
        public readonly ?string $senderNote = null,
        public readonly ?string $spfInclude = null,
        public readonly array $dkim = [],
    ) {
    }

    /** @param list<array{selector: string, record: string}> $dkim */
    public static function passed(?bool $senderVerified = null, ?string $senderNote = null, ?string $spfInclude = null, array $dkim = []): self
    {
        return new self(null, [], $senderVerified, $senderNote, $spfInclude, $dkim);
    }

    /** @param array<string, string> $params */
    public static function failed(string $key, array $params = []): self
    {
        return new self($key, $params);
    }
}
