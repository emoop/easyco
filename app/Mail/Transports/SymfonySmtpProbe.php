<?php

namespace App\Mail\Transports;

use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport as SymfonySmtp;
use Throwable;

final class SymfonySmtpProbe implements SmtpProbe
{
    public function probe(array $config): void
    {
        // The same transport a real send would build. start() = greeting, EHLO, STARTTLS and AUTH; no MAIL FROM, no DATA.
        $transport = app('mail.manager')->createSymfonyTransport($config);

        if (! $transport instanceof SymfonySmtp) {
            return;
        }

        try {
            $transport->start();
        } finally {
            try {
                $transport->stop();
            } catch (Throwable) {
                // the check has its answer already
            }
        }
    }
}
