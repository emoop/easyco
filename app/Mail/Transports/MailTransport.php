<?php

namespace App\Mail\Transports;

use App\Mail\Check\TransportVerification;
use App\Mail\MailConfigurationException;
use Closure;

/**
 * A selectable way of sending mail (mail-design.md §2, «Adding a mail provider»). The sending code never changes when one is added: a transport describes its
 * form fields, turns the stored settings into a `mail.mailers.*` array and checks them before they are saved. An HTTPS-API provider extends ApiMailTransport.
 *
 * In every closure argument:
 *   $value  = fn (string $settingKey): ?string — a trimmed setting, null when empty
 *   $secret = fn (string $settingKey): ?string — a secret in clear; it throws MailConfigurationException when the stored one cannot be read
 */
interface MailTransport
{
    /** The value stored in `mail.transport`. */
    public function key(): string;

    /** Lang key under `mail.` for the Select option. */
    public function label(): string;

    /** The provider's name as messages write it («Brevo», «SMTP»). */
    public function name(): string;

    /** @return list<TransportField> */
    public function fields(): array;

    /** `key` or `password`: which word the errors and buttons use for this transport's secret. */
    public function secretNoun(): string;

    /** @return list<string> setting keys whose values are removed from an error text (the SMTP username) */
    public function scrubbedSettings(): array;

    /** The «current state» line of the settings page. */
    public function statusLine(Closure $value): string;

    /**
     * @return array<string, mixed>
     *
     * @throws MailConfigurationException with a message that never contains a secret
     */
    public function mailerConfig(Closure $value, Closure $secret): array;

    /**
     * The check before saving: READS ONLY, never sends a mail. A blocking problem is TransportVerification::failed(); everything else is passed(), with what the
     * provider says about the sender.
     *
     * @throws MailConfigurationException
     */
    public function verify(Closure $value, Closure $secret, string $fromAddress, int $timeout): TransportVerification;

    /** The SPF include this provider needs; null when there is none to suggest. */
    public function spfInclude(): ?string;

    /**
     * The DKIM records this provider is known to use for a domain (without asking it); empty when unknown.
     *
     * @return list<array{selector: string, record: string}>
     */
    public function dkimRecords(string $domain): array;
}
