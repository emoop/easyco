<?php

namespace App\Providers;

use App\Mail\Transports\ApiMailTransport;
use App\Mail\Transports\MailHttpClient;
use App\Mail\Transports\MailTransports;
use Illuminate\Mail\MailManager;
use Illuminate\Support\ServiceProvider;

/** Registers every HTTPS-API transport of the registry with Laravel's mail manager, once. The key and the timeout come from the mailer config of the send. */
class MailTransportsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->callAfterResolving('mail.manager', static function (MailManager $mail): void {
            foreach ((new MailTransports())->all() as $transport) {
                if ($transport instanceof ApiMailTransport) {
                    $mail->extend($transport->key(), static fn (array $config) => $transport->symfonyTransport(
                        (string) $config['key'],
                        app(MailHttpClient::class)->create((int) ($config['timeout'] ?? ApiMailTransport::QUEUED_TIMEOUT_SECONDS)),
                    ));
                }
            }
        });
    }
}
