<?php

namespace App\Mail\Transports;

use Illuminate\Container\Attributes\Bind;

/** The one door of the SMTP check to a real server, so tests never open a socket. */
#[Bind(SymfonySmtpProbe::class)]
interface SmtpProbe
{
    /**
     * Connect, TLS, EHLO and AUTH with this mailer config, then quit. Nothing is sent.
     *
     * @param array<string, mixed> $config a `mail.mailers.*` SMTP array
     *
     * @throws \Symfony\Component\Mailer\Exception\TransportExceptionInterface
     */
    public function probe(array $config): void;
}
