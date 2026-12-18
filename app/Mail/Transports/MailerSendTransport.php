<?php

namespace App\Mail\Transports;

use App\Mail\Check\TransportVerification;
use EasyCo\Values\EmailAddress;
use Symfony\Component\Mailer\Bridge\MailerSend\Transport\MailerSendApiTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * MailerSend through its HTTPS API (api.mailersend.com/v1).
 *
 * A token may be «Sending access» only: it can send, but a read answers 403. That key is ACCEPTED (the check then cannot look at the domain and says so);
 * only 401 and the account-level 403 codes refuse it.
 */
final class MailerSendTransport extends ApiMailTransport
{
    private const API = 'https://api.mailersend.com/v1';

    /** Account suspended / pending approval / IP not allowed: the key cannot send either. */
    private const ACCOUNT_BLOCKED = '/MS4030[2-5]/';

    public function key(): string
    {
        return 'mailersend';
    }

    public function name(): string
    {
        return 'MailerSend';
    }

    public function keysUrl(): string
    {
        return 'https://www.mailersend.com/help/managing-api-tokens';
    }

    public function symfonyTransport(string $key, HttpClientInterface $client): TransportInterface
    {
        return new MailerSendApiTransport($key, $client);
    }

    public function spfInclude(): ?string
    {
        return '_spf.mailersend.net';
    }

    public function dkimRecords(string $domain): array
    {
        return array_map(
            static fn (string $selector): array => ['selector' => $selector, 'record' => "CNAME {$selector}._domainkey.{$domain} → {$selector}._domainkey.mailersend.net"],
            ['ms1', 'ms2'],
        );
    }

    protected function inspect(HttpClientInterface $client, string $key, string $fromAddress): TransportVerification
    {
        $options = ['headers' => ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json']];
        $response = $client->request('GET', self::API.'/domains?limit=100', $options);
        $status = $response->getStatusCode();

        if ($status === 401 || ($status === 403 && preg_match(self::ACCOUNT_BLOCKED, $response->getContent(false)) === 1)) {
            return $this->rejected();
        }

        if ($status === 403) {
            return TransportVerification::passed(null, 'mail.check.sender_sending_only');
        }

        if ($status !== 200) {
            return $this->providerError($status);
        }

        $domain = self::domainOf($fromAddress);
        $verified = false;
        $dkim = [];
        $include = null;

        foreach ((array) ($response->toArray(false)['data'] ?? []) as $row) {
            if (strtolower((string) ($row['name'] ?? '')) !== $domain) {
                continue;
            }

            $verified = ($row['is_verified'] ?? false) === true;
            $records = (array) ($this->tryRead($client, self::API.'/domains/'.rawurlencode((string) ($row['id'] ?? '')).'/dns-records', $options)['data'] ?? []);

            if (preg_match('/include:(\S+)/', (string) ($records['spf']['value'] ?? ''), $match) === 1) {
                $include = strtolower($match[1]);
            }

            foreach ($records as $record) {
                $host = rtrim((string) (is_array($record) ? ($record['hostname'] ?? '') : ''), '.');
                $selector = self::selectorOf($host);

                if ($selector !== null) {
                    $dkim[] = ['selector' => $selector, 'record' => trim((string) ($record['type'] ?? '').' '.$host.' → '.(string) ($record['value'] ?? ''))];
                }
            }
        }

        if (! $verified) {
            $identities = $this->tryRead($client, self::API.'/identities?limit=10&query='.rawurlencode($fromAddress), $options);

            foreach ((array) ($identities['data'] ?? []) as $identity) {
                if (EmailAddress::normalise((string) ($identity['email'] ?? '')) === EmailAddress::normalise($fromAddress) && ($identity['is_verified'] ?? false) === true) {
                    $verified = true;
                }
            }
        }

        return TransportVerification::passed($verified, spfInclude: $include, dkim: $dkim);
    }
}
