<?php

namespace App\Mail\Transports;

use App\Mail\Check\TransportVerification;
use App\Mail\MailConfigurationException;
use App\Mail\MailErrors;
use App\Mail\MailHeader;
use Closure;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final class SmtpTransport implements MailTransport
{
    public const HOST = 'mail.smtp.host';

    public const PORT = 'mail.smtp.port';

    public const ENCRYPTION = 'mail.smtp.encryption';

    public const USERNAME = 'mail.smtp.username';

    public const PASSWORD = 'mail.smtp.password';

    public const HOST_PATTERN = '/^[A-Za-z0-9]([A-Za-z0-9.\-]{0,251}[A-Za-z0-9])?$/';

    public function key(): string
    {
        return 'smtp';
    }

    public function label(): string
    {
        return 'transport.smtp';
    }

    public function name(): string
    {
        return 'SMTP';
    }

    public function secretNoun(): string
    {
        return 'password';
    }

    public function scrubbedSettings(): array
    {
        return [self::USERNAME];
    }

    public function statusLine(Closure $value): string
    {
        return __('mail.status.smtp', [
            'host' => MailHeader::clean((string) $value(self::HOST), 120),
            'port' => MailHeader::clean($value(self::PORT) ?? '587', 5),
        ]);
    }

    public function spfInclude(): ?string
    {
        return null;
    }

    public function dkimRecords(string $domain): array
    {
        return [];
    }

    public function fields(): array
    {
        return [
            new TransportField('smtp_host', self::HOST, TransportField::TEXT, 'smtp.host', required: true, rules: ['regex:'.self::HOST_PATTERN], max: 253),
            new TransportField('smtp_port', self::PORT, TransportField::NUMBER, 'smtp.port', required: true, default: '587', rules: ['integer'], min: 1, max: 65535),
            new TransportField('smtp_encryption', self::ENCRYPTION, TransportField::SELECT, 'smtp.encryption', required: true, default: 'tls', options: [
                'tls' => 'smtp.encryption_tls',
                'ssl' => 'smtp.encryption_ssl',
                'none' => 'smtp.encryption_none',
            ]),
            new TransportField('smtp_username', self::USERNAME, TransportField::TEXT, 'smtp.username', max: 255),
            new TransportField('smtp_password', self::PASSWORD, TransportField::SECRET, 'smtp.password', max: 500),
        ];
    }

    public function mailerConfig(Closure $value, Closure $secret): array
    {
        $host = $value(self::HOST) ?? '';

        if (preg_match(self::HOST_PATTERN, $host) !== 1) {
            throw new MailConfigurationException('The SMTP host is not valid.');
        }

        $port = $value(self::PORT) ?? '587';

        if (! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            throw new MailConfigurationException('The SMTP port is not valid.');
        }

        $encryption = $value(self::ENCRYPTION) ?? 'tls';

        return [
            'transport' => 'smtp',
            'host' => $host,
            'port' => (int) $port,
            // "ssl" = implicit TLS (smtps); "tls" negotiates STARTTLS when the server offers it.
            'scheme' => $encryption === 'ssl' ? 'smtps' : 'smtp',
            'username' => $value(self::USERNAME),
            'password' => $secret(self::PASSWORD),
            'timeout' => 15,
        ];
    }

    public function verify(Closure $value, Closure $secret, string $fromAddress, int $timeout): TransportVerification
    {
        $config = ['timeout' => $timeout] + $this->mailerConfig($value, $secret);

        try {
            app(SmtpProbe::class)->probe($config);
        } catch (TransportExceptionInterface $e) {
            return $this->refusal($e, $config);
        }

        return TransportVerification::passed();
    }

    /**
     * The plain reason of a failed connection. A port that a host blocks does not answer: a timeout or a failed connection on 587 / 465.
     *
     * @param array<string, mixed> $config
     */
    private function refusal(TransportExceptionInterface $e, array $config): TransportVerification
    {
        $message = $e->getMessage();
        $server = ['host' => (string) $config['host'], 'port' => (string) $config['port']];

        if (preg_match('/getaddrinfo|Name or service not known|No such host/i', $message) === 1) {
            return TransportVerification::failed('mail.check.smtp_unreachable', $server);
        }

        if (in_array($e->getCode(), [530, 534, 535], true) || preg_match('/authenticat/i', $message) === 1) {
            return TransportVerification::failed('mail.check.smtp_auth');
        }

        if (preg_match('/SSL operation failed|certificate|STARTTLS|TLS required|wrong version number|enable crypto/i', $message) === 1) {
            return TransportVerification::failed('mail.check.smtp_tls');
        }

        if (preg_match('/could not be established|timed out|timeout/i', $message) === 1) {
            return TransportVerification::failed(in_array((int) $config['port'], [465, 587], true) ? 'mail.check.smtp_port_blocked' : 'mail.check.smtp_unreachable', $server);
        }

        return TransportVerification::failed('mail.check.smtp_refused', [
            'reason' => MailErrors::sanitise($message, array_values(array_filter([(string) ($config['username'] ?? ''), (string) ($config['password'] ?? '')]))),
        ]);
    }
}
