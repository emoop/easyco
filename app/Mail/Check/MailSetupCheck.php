<?php

namespace App\Mail\Check;

use App\Jobs\QueueHeartbeat;
use App\Mail\Dns\DnsChecker;
use App\Mail\MailConfigurationException;
use App\Mail\MailConfigurator;
use App\Mail\SenderIdentity;
use App\Mail\Transports\MailTransport;
use Closure;
use Throwable;

/**
 * THE owner of «can this mail setup send?» (mail-design.md §2.2; validation-architecture.md §3.2). The settings page runs it on the submitted values before
 * anything is written, and again on «check again»; nothing else decides it.
 *
 * Blocking (nothing is saved): the transport's own read-only check (the key or the login is refused, or the server cannot be reached).
 * Warnings (saved anyway): what really sends, the sender at the provider, SPF / DKIM in DNS, the queue worker.
 */
final class MailSetupCheck
{
    public const TIMEOUT_SECONDS = 10;

    public function __construct(
        private readonly MailVerifier $verifier,
        private readonly DnsChecker $dns,
    ) {
    }

    /**
     * @param MailTransport|null        $transport null = the server's own setting (.env)
     * @param Closure(string): ?string $value      a setting of the setup being checked
     * @param Closure(string): ?string $secret     its secret in clear
     */
    public function run(?MailTransport $transport, Closure $value, Closure $secret): MailCheckResult
    {
        $from = MailConfigurator::fromAddress($value('mail.from.transactional.address'));
        $verification = null;
        $failure = null;

        if ($transport !== null) {
            try {
                $verification = $this->verifier->verify($transport, $value, $secret, $from, self::TIMEOUT_SECONDS);
            } catch (MailConfigurationException $e) {
                $verification = TransportVerification::failed('mail.check.configuration', ['reason' => $e->getMessage()]);
            }

            if ($verification->failure !== null) {
                $failure = ['key' => $verification->failure, 'params' => $verification->params];
            }
        }

        $lines = [$this->delivery($transport)];

        if ($from === MailConfigurator::PLACEHOLDER_ADDRESS) {
            $lines[] = self::warn('mail.check.sender_placeholder', ['address' => $from]);
        } else {
            if ($failure === null && $transport !== null) {
                $lines[] = $this->sender($transport, $verification, $from);
            }

            array_push($lines, ...$this->dnsLines($transport, $verification, (string) SenderIdentity::domainOf($from), $value));
        }

        $lines[] = QueueHeartbeat::isAlive() ? self::ok('mail.check.queue_alive') : self::warn('mail.check.queue_stale');

        return new MailCheckResult($failure, array_values(array_filter($lines)), now()->getTimestamp());
    }

    /** What really sends. @return array{ok: bool, key: string, params: array<string, string>} */
    private function delivery(?MailTransport $transport): array
    {
        if (MailConfigurator::sandboxOn()) {
            return self::warn('mail.check.delivery_sandbox');
        }

        if ($transport === null) {
            $mailer = (string) config('mail.default');

            return MailConfigurator::recordsOnly($mailer)
                ? self::warn('mail.check.delivery_recorded', ['mailer' => $mailer])
                : self::ok('mail.check.delivery_server', ['mailer' => $mailer]);
        }

        return self::ok('mail.check.delivery_through', ['provider' => $transport->name()]);
    }

    /** @return array{ok: bool, key: string, params: array<string, string>}|null null = this transport cannot say */
    private function sender(MailTransport $transport, TransportVerification $verification, string $from): ?array
    {
        $params = ['address' => $from, 'provider' => $transport->name()];

        return match (true) {
            $verification->senderVerified === true => self::ok('mail.check.sender_verified', $params),
            $verification->senderVerified === false => self::warn('mail.check.sender_unverified', $params),
            $verification->senderNote !== null => self::warn($verification->senderNote, $params),
            default => null,
        };
    }

    /** @return list<array{ok: bool, key: string, params: array<string, string>}> */
    private function dnsLines(?MailTransport $transport, ?TransportVerification $verification, string $domain, Closure $value): array
    {
        // What the merchant typed wins, then what the provider says for this domain, then what the provider is known to use.
        $include = $value('mail.dns.include') ?? $verification?->spfInclude ?? $transport?->spfInclude();
        $known = $verification !== null && $verification->dkim !== [] ? $verification->dkim : ($transport?->dkimRecords($domain) ?? []);
        $typed = $value('mail.dns.selector');
        $selectors = $typed !== null ? [$typed] : array_column($known, 'selector');
        $provider = $transport?->name() ?? (string) __('mail.check.your_provider');

        try {
            $spf = $this->statusOf($this->dns->check($domain, $include), $include !== null ? 'spf_include' : 'spf');
            $dkim = array_map(fn (string $selector): string => $this->statusOf($this->dns->check($domain, null, $selector), 'dkim'), $selectors);
        } catch (Throwable) {
            return [self::warn('mail.check.dns_failed', ['domain' => $domain])];
        }

        $records = array_values(array_filter($known, static fn (array $row): bool => $typed === null || $row['selector'] === strtolower($typed)));

        return [
            match (true) {
                $spf === DnsChecker::OK => self::ok('mail.check.spf_ok', ['domain' => $domain]),
                $spf === DnsChecker::SKIPPED => self::warn('mail.check.dns_failed', ['domain' => $domain]),
                $include !== null => self::warn('mail.check.spf_missing', ['domain' => $domain, 'include' => $include]),
                default => self::warn('mail.check.spf_missing_unknown', ['domain' => $domain, 'provider' => $provider]),
            },
            match (true) {
                $dkim === [] => self::warn('mail.check.dkim_unchecked', ['domain' => $domain, 'provider' => $provider]),
                array_unique($dkim) === [DnsChecker::OK] => self::ok('mail.check.dkim_ok', ['domain' => $domain]),
                in_array(DnsChecker::SKIPPED, $dkim, true) => self::warn('mail.check.dns_failed', ['domain' => $domain]),
                $records !== [] => self::warn('mail.check.dkim_missing', ['domain' => $domain, 'records' => implode('; ', array_column($records, 'record'))]),
                default => self::warn('mail.check.dkim_missing_unknown', ['domain' => $domain, 'provider' => $provider, 'selector' => implode(', ', $selectors)]),
            },
        ];
    }

    /** @param list<array{check: string, status: string}> $results */
    private function statusOf(array $results, string $check): string
    {
        foreach ($results as $result) {
            if ($result['check'] === $check) {
                return $result['status'];
            }
        }

        return DnsChecker::INVALID;
    }

    /**
     * @param array<string, string> $params
     * @return array{ok: bool, key: string, params: array<string, string>}
     */
    private static function ok(string $key, array $params = []): array
    {
        return ['ok' => true, 'key' => $key, 'params' => $params];
    }

    /**
     * @param array<string, string> $params
     * @return array{ok: bool, key: string, params: array<string, string>}
     */
    private static function warn(string $key, array $params = []): array
    {
        return ['ok' => false, 'key' => $key, 'params' => $params];
    }
}
