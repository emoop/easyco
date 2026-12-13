<?php

namespace App\Mail\Check;

/**
 * The result of one setup check. `failure` blocks the save; `lines` are the warnings checklist (✓ / ⚠), kept as lang keys and parameters so they can be
 * stored and shown again later.
 */
final class MailCheckResult
{
    /**
     * @param array{key: string, params: array<string, string>}|null            $failure
     * @param list<array{ok: bool, key: string, params: array<string, string>}> $lines
     */
    public function __construct(
        public readonly ?array $failure,
        public readonly array $lines,
        public readonly int $checkedAt,
    ) {
    }

    public function failureText(): ?string
    {
        return $this->failure === null ? null : __($this->failure['key'], $this->failure['params']);
    }
}
