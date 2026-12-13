<?php

namespace Tests\Feature\Mail;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * MAIL-1: what the two providers' APIs answer in the tests (shapes from their documentation). Nothing here is a real key or a real request: every client is a
 * MockHttpClient (Tests\Concerns\FakesMailNetwork).
 */
trait ProvidesMailAnswers
{
    /** Not a real key: a marker the tests look for where it must never appear. */
    private const API_KEY = 'test-key-NOT-REAL-7f3a91';

    private static function reply(array $body, int $status = 200, array $headers = []): MockResponse
    {
        return new MockResponse((string) json_encode($body), ['http_code' => $status, 'response_headers' => $headers]);
    }

    private static function timedOut(): MockResponse
    {
        return new MockResponse('', ['error' => 'Idle timeout reached for the provider.']);
    }

    /**
     * A provider with an accepted key. `$verified` = the sender's domain is verified there; `$status` = the answer of the authenticated read.
     *
     * @return \Closure(string, string): MockResponse
     */
    private static function provider(string $provider, bool $verified = true, int $status = 200, string $domain = 'shop.example'): \Closure
    {
        return static function (string $method, string $url) use ($provider, $verified, $status, $domain): MockResponse {
            $path = (string) parse_url($url, PHP_URL_PATH);

            if ($method === 'POST') {
                return $provider === 'brevo' ? self::reply(['messageId' => '<1@brevo>'], 201) : new MockResponse('', ['http_code' => 202, 'response_headers' => ['x-message-id' => 'abc']]);
            }

            if ($status !== 200) {
                return self::reply(['message' => 'refused'], $status);
            }

            if ($provider === 'brevo') {
                return match (true) {
                    $path === '/v3/account' => self::reply(['email' => 'owner@shop.example']),
                    $path === '/v3/senders' => self::reply(['senders' => []]),
                    $path === '/v3/senders/domains' => self::reply(['domains' => [['domain_name' => $domain, 'authenticated' => $verified, 'verified' => $verified]]]),
                    default => self::reply(['domain' => $domain, 'dns_records' => [
                        'brevo_code' => ['type' => 'TXT', 'host_name' => '@', 'value' => 'brevo-code:1'],
                        'dkim_record' => ['type' => 'TXT', 'host_name' => 'mail._domainkey.', 'value' => 'k=rsa;p=ABC'],
                    ]]),
                };
            }

            return match (true) {
                $path === '/v1/domains' => self::reply(['data' => [['id' => 'd1', 'name' => $domain, 'is_verified' => $verified]]]),
                $path === '/v1/identities' => self::reply(['data' => []]),
                default => self::reply(['data' => [
                    'spf' => ['hostname' => $domain, 'type' => 'TXT', 'value' => 'v=spf1 include:_spf.mailersend.net -all'],
                    'dkim_ms1' => ['hostname' => 'ms1._domainkey.'.$domain, 'type' => 'CNAME', 'value' => 'ms1._domainkey.mailersend.net'],
                    'dkim_ms2' => ['hostname' => 'ms2._domainkey.'.$domain, 'type' => 'CNAME', 'value' => 'ms2._domainkey.mailersend.net'],
                    'return_path' => ['hostname' => 'mta.'.$domain, 'type' => 'CNAME', 'value' => 'mailersend.net'],
                ]]),
            };
        };
    }
}
