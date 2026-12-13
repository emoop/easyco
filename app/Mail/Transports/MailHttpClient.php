<?php

namespace App\Mail\Transports;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The ONE door to a mail provider's HTTPS API, for sending and for the check on save: a test replaces it with a mock client, so no test ever reaches a
 * provider. The timeout covers the whole request (10 s for the test send and the check, 20 s for a queued job).
 */
class MailHttpClient
{
    public function create(int $timeout): HttpClientInterface
    {
        return HttpClient::create(['timeout' => $timeout, 'max_duration' => $timeout]);
    }
}
