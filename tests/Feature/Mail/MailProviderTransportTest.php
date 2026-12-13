<?php

namespace Tests\Feature\Mail;

use App\Mail\Check\MailVerifier;
use App\Mail\MailConfigurationException;
use App\Mail\MailConfigurator;
use App\Mail\MailErrors;
use App\Mail\RenderedMail;
use App\Mail\RenderedMailable;
use App\Mail\Transports\MailTransports;
use App\Settings\Contracts\SiteSettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/** MAIL-1: the two HTTPS-API transports and the SMTP check, each through a faked network. */
class MailProviderTransportTest extends TestCase
{
    use ProvidesMailAnswers;
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: string, 2: string}> provider, send URL, the header that carries the key */
    /** @return array<string, array{string}> for the tests that take only the provider */
    public static function providerKeys(): array
    {
        return ['brevo' => ['brevo'], 'mailersend' => ['mailersend']];
    }

    public static function providers(): array
    {
        return [
            'brevo' => ['brevo', 'https://api.brevo.com/v3/smtp/email', 'api-key: '],
            'mailersend' => ['mailersend', 'https://api.mailersend.com/v1/email', 'Authorization: Bearer '],
        ];
    }

    private function storeProvider(string $provider): void
    {
        $settings = app(SiteSettingsRepository::class);
        $settings->set('mail.transport', $provider);
        $settings->set('mail.'.$provider.'.api_key', Crypt::encryptString(self::API_KEY));
        $settings->set('mail.from.transactional.address', 'orders@shop.example');
    }

    private function send(?int $timeout = null): void
    {
        $sender = app(MailConfigurator::class)->apply('transactional', $timeout);

        Mail::mailer($sender->mailer)->to('buyer@example.net')->send(new RenderedMailable(new RenderedMail('Subject', '<p>Body</p>', 'Body'), $sender));
    }

    private function verify(string $provider, ?string $typed = self::API_KEY): \App\Mail\Check\TransportVerification
    {
        $typedSecrets = $typed === null ? [] : ['mail.'.$provider.'.api_key' => $typed];

        return app(MailVerifier::class)->verify(
            app(MailTransports::class)->find($provider),
            static fn (string $key): ?string => null,
            app(MailConfigurator::class)->secretReader($typedSecrets, 'key'),
            'orders@shop.example',
            10,
        );
    }

    #[DataProvider('providerKeys')]
    public function test_the_mailer_config_carries_the_decrypted_key_and_a_20_second_timeout(string $provider): void
    {
        $this->storeProvider($provider);

        $this->assertSame('easyco', app(MailConfigurator::class)->apply('transactional')->mailer);
        $this->assertSame(['transport' => $provider, 'key' => self::API_KEY, 'timeout' => 20], config('mail.mailers.easyco'));
    }

    #[DataProvider('providers')]
    public function test_a_mail_is_sent_through_the_providers_api_with_the_key(string $provider, string $url, string $header): void
    {
        $this->storeProvider($provider);
        $api = $this->fakeProviderApi(self::provider($provider));

        $this->send();
        $this->send(10);

        $this->assertCount(2, $api->requests);
        $this->assertSame(['POST', $url], [$api->requests[0]['method'], $api->requests[0]['url']]);
        $this->assertStringContainsString($header.self::API_KEY, implode("\n", $api->requests[0]['options']['headers']));
        $this->assertStringContainsString('buyer@example.net', (string) $api->requests[0]['options']['body']);
        $this->assertSame([20, 10], $api->timeouts, 'a queued job gets 20 s, the test send 10 s');
    }

    public function test_the_real_client_gets_the_timeout_for_the_whole_request(): void
    {
        $client = (new \App\Mail\Transports\MailHttpClient())->create(10);
        $options = (new \ReflectionProperty($client, 'defaultOptions'))->getValue($client);

        $this->assertEquals(10, $options['timeout']);
        $this->assertEquals(10, $options['max_duration']);
    }

    #[DataProvider('providerKeys')]
    public function test_a_send_without_a_stored_key_is_a_plain_configuration_error(string $provider): void
    {
        app(SiteSettingsRepository::class)->set('mail.transport', $provider);

        $this->expectException(MailConfigurationException::class);

        app(MailConfigurator::class)->apply('transactional');
    }

    #[DataProvider('providerKeys')]
    public function test_verify_accepts_a_key_the_provider_accepts(string $provider): void
    {
        $api = $this->fakeProviderApi(self::provider($provider));

        $result = $this->verify($provider);

        $this->assertNull($result->failure);
        $this->assertTrue($result->senderVerified);
        $this->assertNotSame([], $result->dkim, 'the records the provider asks for');
        $this->assertSame([10], $api->timeouts);

        foreach ($api->requests as $request) {
            $this->assertSame('GET', $request['method'], 'the check only reads');
        }
    }

    #[DataProvider('providerKeys')]
    public function test_verify_refuses_a_key_the_provider_answers_401(string $provider): void
    {
        $this->fakeProviderApi(self::provider($provider, status: 401));

        $result = $this->verify($provider);

        $this->assertSame('mail.check.key_rejected', $result->failure);
        $this->assertSame(__('mail.'.$provider.'.where'), $result->params['where']);
    }

    public function test_verify_refuses_a_403_of_brevo_and_an_account_block_of_mailersend(): void
    {
        $this->fakeProviderApi(self::provider('brevo', status: 403));
        $this->assertSame('mail.check.key_rejected', $this->verify('brevo')->failure);

        $this->fakeProviderApi(static fn () => self::reply(['message' => 'Your account is suspended. #MS40302'], 403));
        $this->assertSame('mail.check.key_rejected', $this->verify('mailersend')->failure);
    }

    public function test_a_mailersend_key_that_may_only_send_is_accepted_and_says_the_sender_was_not_checked(): void
    {
        $this->fakeProviderApi(static fn () => self::reply(['message' => "The custom API token you're using doesn't have the required permissions. #MS40301"], 403));

        $result = $this->verify('mailersend');

        $this->assertNull($result->failure);
        $this->assertNull($result->senderVerified);
        $this->assertSame('mail.check.sender_sending_only', $result->senderNote);
    }

    public function test_brevo_refusing_the_servers_ip_address_says_so(): void
    {
        $this->fakeProviderApi(static fn () => self::reply(['message' => 'We have detected you are using an unrecognised IP address 10.0.0.1.'], 401));

        $this->assertSame('mail.check.brevo_ip', $this->verify('brevo')->failure);
    }

    #[DataProvider('providerKeys')]
    public function test_verify_says_it_cannot_reach_the_provider_on_a_timeout(string $provider): void
    {
        $this->fakeProviderApi(static fn () => self::timedOut());

        $this->assertSame('mail.check.unreachable', $this->verify($provider)->failure);
    }

    #[DataProvider('providerKeys')]
    public function test_verify_does_not_accept_a_key_on_a_server_error(string $provider): void
    {
        $this->fakeProviderApi(self::provider($provider, status: 500));

        $result = $this->verify($provider);

        $this->assertSame('mail.check.provider_error', $result->failure);
        $this->assertSame('500', $result->params['status']);
    }

    #[DataProvider('providerKeys')]
    public function test_verify_reports_an_unverified_sender(string $provider): void
    {
        $this->fakeProviderApi(self::provider($provider, verified: false));

        $result = $this->verify($provider);

        $this->assertNull($result->failure, 'a warning, not a stop');
        $this->assertFalse($result->senderVerified);
    }

    public function test_a_verified_sender_address_counts_even_when_the_domain_is_not_listed(): void
    {
        $this->fakeProviderApi(static fn (string $method, string $url) => str_ends_with($url, '/senders')
            ? self::reply(['senders' => [['email' => 'Orders@Shop.Example', 'active' => true]]])
            : self::reply(['domains' => []]));
        $this->assertTrue($this->verify('brevo')->senderVerified);

        $this->fakeProviderApi(static fn (string $method, string $url) => str_contains($url, '/identities')
            ? self::reply(['data' => [['email' => 'orders@shop.example', 'is_verified' => true]]])
            : self::reply(['data' => []]));
        $this->assertTrue($this->verify('mailersend')->senderVerified);
    }

    #[DataProvider('providerKeys')]
    public function test_a_timeout_during_a_send_is_transient_and_a_401_is_permanent(string $provider): void
    {
        $this->storeProvider($provider);

        foreach ([[self::timedOut(), false], [new MockResponse('{"message":"Key not found"}', ['http_code' => 401]), true]] as [$response, $permanent]) {
            $this->fakeProviderApi(static fn () => $response);

            try {
                $this->send();
                $this->fail('the send must fail');
            } catch (HttpTransportException $e) {
                $this->assertSame($permanent, MailErrors::isPermanent($e));
            }
        }
    }

    // ---- SMTP ----------------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: int, 2: string, 3: string}> message, code, port, expected lang key */
    public static function smtpRefusals(): array
    {
        $unreachable = 'Connection could not be established with host "smtp.provider.example:%s": stream_socket_client(): Unable to connect (Connection timed out)';

        return [
            'blocked 587' => [sprintf($unreachable, '587'), 0, '587', 'mail.check.smtp_port_blocked'],
            'blocked 465' => ['Connection to "ssl://smtp.provider.example:465" timed out.', 0, '465', 'mail.check.smtp_port_blocked'],
            'another port' => [sprintf($unreachable, '2525'), 0, '2525', 'mail.check.smtp_unreachable'],
            'unknown host' => ['Connection could not be established with host "x:587": stream_socket_client(): php_network_getaddresses: getaddrinfo failed', 0, '587', 'mail.check.smtp_unreachable'],
            'bad password' => ['Failed to authenticate on SMTP server with username "bob" using the following authenticators: "LOGIN".', 535, '587', 'mail.check.smtp_auth'],
            'tls' => ['Connection could not be established with host "ssl://x:587": stream_socket_client(): SSL operation failed with code 1. wrong version number', 0, '587', 'mail.check.smtp_tls'],
            'other' => ['Expected response code "220" but got code "554".', 554, '587', 'mail.check.smtp_refused'],
        ];
    }

    #[DataProvider('smtpRefusals')]
    public function test_the_smtp_check_turns_a_failure_into_a_plain_reason(string $message, int $code, string $port, string $expected): void
    {
        $probe = $this->fakeSmtpServer(static fn () => throw new TransportException($message, $code));
        $settings = ['mail.smtp.host' => 'smtp.provider.example', 'mail.smtp.port' => $port, 'mail.smtp.username' => 'bob'];

        $result = app(MailTransports::class)->find('smtp')->verify(
            static fn (string $key): ?string => $settings[$key] ?? null,
            static fn (string $key): ?string => 'hunter2pass',
            'orders@shop.example',
            10,
        );

        $this->assertSame($expected, $result->failure);
        $this->assertSame(10, $probe->configs[0]['timeout']);
        $this->assertStringNotContainsString('hunter2pass', json_encode($result->params));
    }
}
