<?php

namespace App\Mail\Transports;

use App\Mail\Check\TransportVerification;
use App\Mail\MailConfigurationException;
use Closure;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * A provider that is reached through its HTTPS API with ONE secret key. A subclass gives its names, its Symfony bridge transport and its read-only check: is the
 * key accepted, and is the sender verified there. MailTransportsServiceProvider registers every subclass in the registry with Mail::extend() once.
 */
abstract class ApiMailTransport implements MailTransport
{
    /** A queued job; the test send and the check pass their own, shorter one. */
    public const QUEUED_TIMEOUT_SECONDS = 20;

    /** The provider's page that lists or explains its API keys. */
    abstract public function keysUrl(): string;

    /** The Symfony bridge transport for this key. */
    abstract public function symfonyTransport(string $key, HttpClientInterface $client): TransportInterface;

    /**
     * The one authenticated read of the check, and what the provider says about the sender. A request that cannot be made (timeout, no connection) may simply
     * throw: verify() turns it into the plain «cannot reach» message.
     */
    abstract protected function inspect(HttpClientInterface $client, string $key, string $fromAddress): TransportVerification;

    public function label(): string
    {
        return 'transport.'.$this->key();
    }

    public function secretSettingKey(): string
    {
        return 'mail.'.$this->key().'.api_key';
    }

    public function fields(): array
    {
        return [new TransportField($this->key().'_api_key', $this->secretSettingKey(), TransportField::SECRET, 'secret.api_key', max: 500)];
    }

    public function secretNoun(): string
    {
        return 'key';
    }

    public function scrubbedSettings(): array
    {
        return [];
    }

    public function statusLine(Closure $value): string
    {
        return __('mail.status.api', ['provider' => $this->name()]);
    }

    public function mailerConfig(Closure $value, Closure $secret): array
    {
        $key = $secret($this->secretSettingKey())
            ?? throw new MailConfigurationException(__('mail.errors.key_missing', ['provider' => $this->name()]));

        return ['transport' => $this->key(), 'key' => $key, 'timeout' => self::QUEUED_TIMEOUT_SECONDS];
    }

    final public function verify(Closure $value, Closure $secret, string $fromAddress, int $timeout): TransportVerification
    {
        $key = $secret($this->secretSettingKey());

        if ($key === null) {
            return TransportVerification::failed('mail.check.key_missing', ['provider' => $this->name()]);
        }

        try {
            return $this->inspect(app(MailHttpClient::class)->create($timeout), $key, $fromAddress);
        } catch (TransportExceptionInterface) {
            return TransportVerification::failed('mail.check.unreachable', ['provider' => $this->name()]);
        }
    }

    protected function rejected(): TransportVerification
    {
        return TransportVerification::failed('mail.check.key_rejected', ['provider' => $this->name(), 'where' => __('mail.'.$this->key().'.where')]);
    }

    protected function providerError(int $status): TransportVerification
    {
        return TransportVerification::failed('mail.check.provider_error', ['provider' => $this->name(), 'status' => (string) $status]);
    }

    /**
     * A second, optional read: its failure never blocks a save (the key is already accepted).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>|null null = could not be read
     */
    protected function tryRead(HttpClientInterface $client, string $url, array $options): ?array
    {
        try {
            $response = $client->request('GET', $url, $options);

            return $response->getStatusCode() === 200 ? $response->toArray(false) : null;
        } catch (Throwable) {
            return null;
        }
    }

    protected static function domainOf(string $address): string
    {
        return strtolower(substr($address, (int) strrpos($address, '@') + 1));
    }

    /** The selector of a DKIM host name: «mail._domainkey.example.com.» → «mail». Null when it is not a DKIM name. */
    protected static function selectorOf(string $host): ?string
    {
        $at = stripos($host, '._domainkey');

        return $at === false || $at === 0 ? null : strtolower(substr($host, 0, $at));
    }
}
