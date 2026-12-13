<?php

namespace Tests\Concerns;

use App\Mail\Dns\DnsLookup;
use App\Mail\Transports\MailHttpClient;
use App\Mail\Transports\SmtpProbe;
use LogicException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * MAIL-1: the three doors a mail setup reaches the outside world through (a provider's HTTPS API, an SMTP server, DNS), replaced in EVERY test
 * (Tests\TestCase::setUp). By default a provider request or an SMTP connection is a loud error and DNS sees nothing; a test says what they answer.
 */
trait FakesMailNetwork
{
    protected function fakeMailNetwork(): void
    {
        $this->fakeProviderApi(static fn (string $method, string $url): never => throw new LogicException('A test reached a mail provider: '.$method.' '.$url));
        $this->fakeSmtpServer(static fn (): never => throw new LogicException('A test reached an SMTP server.'));
        $this->fakeDns([]);
    }

    /**
     * @param callable(string, string, array<string, mixed>): MockResponse $answer method, url, request options
     * @return object{requests: list<array{method: string, url: string, options: array<string, mixed>}>, timeouts: list<int>}
     */
    protected function fakeProviderApi(callable $answer): object
    {
        $factory = new class($answer) extends MailHttpClient {
            /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
            public array $requests = [];

            /** @var list<int> the timeout of every client that was asked for */
            public array $timeouts = [];

            /** @param callable $answer */
            public function __construct(private $answer)
            {
            }

            public function create(int $timeout): HttpClientInterface
            {
                $this->timeouts[] = $timeout;

                return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
                    $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

                    return ($this->answer)($method, $url, $options);
                });
            }
        };

        $this->app->instance(MailHttpClient::class, $factory);

        return $factory;
    }

    /**
     * @param callable(array<string, mixed>): void $answer the SMTP mailer config; throw to refuse
     * @return object{configs: list<array<string, mixed>>}
     */
    protected function fakeSmtpServer(callable $answer): object
    {
        $probe = new class($answer) implements SmtpProbe {
            /** @var list<array<string, mixed>> */
            public array $configs = [];

            /** @param callable $answer */
            public function __construct(private $answer)
            {
            }

            public function probe(array $config): void
            {
                $this->configs[] = $config;
                ($this->answer)($config);
            }
        };

        $this->app->instance(SmtpProbe::class, $probe);

        return $probe;
    }

    /** @param array<string, list<string>> $records host => TXT / CNAME strings */
    protected function fakeDns(array $records): void
    {
        $this->app->instance(DnsLookup::class, new class($records) implements DnsLookup {
            public function __construct(private readonly array $records)
            {
            }

            public function lookup(string $host, bool $includeCname = false): array
            {
                return $this->records[$host] ?? [];
            }
        });
    }
}
