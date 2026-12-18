<?php

namespace App\Mail\Transports;

use App\Mail\Check\TransportVerification;
use EasyCo\Values\EmailAddress;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoApiTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Brevo through its HTTPS API (api.brevo.com/v3). The key is an API key, not an SMTP key. */
final class BrevoTransport extends ApiMailTransport
{
    private const API = 'https://api.brevo.com/v3';

    public function key(): string
    {
        return 'brevo';
    }

    public function name(): string
    {
        return 'Brevo';
    }

    public function keysUrl(): string
    {
        return 'https://app.brevo.com/settings/keys/api';
    }

    public function symfonyTransport(string $key, HttpClientInterface $client): TransportInterface
    {
        return new BrevoApiTransport($key, $client);
    }

    public function spfInclude(): ?string
    {
        return 'spf.brevo.com';
    }

    /** Brevo's DKIM selector and value are per account and per domain: only its API knows them. */
    public function dkimRecords(string $domain): array
    {
        return [];
    }

    protected function inspect(HttpClientInterface $client, string $key, string $fromAddress): TransportVerification
    {
        $options = ['headers' => ['api-key' => $key, 'accept' => 'application/json']];
        $response = $client->request('GET', self::API.'/account', $options);
        $status = $response->getStatusCode();

        // Brevo documents 400 for a bad request; a GET of the account has no parameters, so a 400 is about the key as well.
        if (in_array($status, [400, 401, 403], true)) {
            // Brevo can refuse requests from IP addresses it does not know, with a valid key.
            return str_contains($response->getContent(false), 'IP address')
                ? TransportVerification::failed('mail.check.brevo_ip')
                : $this->rejected();
        }

        if ($status !== 200) {
            return $this->providerError($status);
        }

        $from = EmailAddress::normalise($fromAddress);
        $domain = self::domainOf($fromAddress);
        $senders = $this->tryRead($client, self::API.'/senders', $options);
        $domains = $this->tryRead($client, self::API.'/senders/domains', $options);

        $verified = false;

        foreach ((array) ($senders['senders'] ?? []) as $sender) {
            if (EmailAddress::normalise((string) ($sender['email'] ?? '')) === $from && ($sender['active'] ?? false) === true) {
                $verified = true;
            }
        }

        $knownDomain = false;

        foreach ((array) ($domains['domains'] ?? []) as $row) {
            if (strtolower((string) ($row['domain_name'] ?? '')) === $domain) {
                $knownDomain = true;
                $verified = $verified || ($row['authenticated'] ?? false) === true || ($row['verified'] ?? false) === true;
            }
        }

        $dkim = [];

        if ($knownDomain) {
            $details = $this->tryRead($client, self::API.'/senders/domains/'.rawurlencode($domain), $options);

            foreach ((array) ($details['dns_records'] ?? []) as $record) {
                $host = rtrim((string) ($record['host_name'] ?? ''), '.');
                $selector = self::selectorOf($host);

                if ($selector !== null) {
                    $full = str_ends_with(strtolower($host), $domain) ? $host : $host.'.'.$domain;
                    $dkim[] = ['selector' => $selector, 'record' => trim((string) ($record['type'] ?? 'TXT').' '.$full.' → '.(string) ($record['value'] ?? ''))];
                }
            }
        }

        // A sender that was not found because a list could not be read is «unknown», not «not verified».
        if (! $verified && ($senders === null || $domains === null)) {
            return TransportVerification::passed(null, 'mail.check.sender_unknown', dkim: $dkim);
        }

        return TransportVerification::passed($verified, dkim: $dkim);
    }
}
