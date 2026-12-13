<?php

namespace App\Mail\Check;

use App\Mail\Transports\MailTransport;
use Closure;
use Illuminate\Container\Attributes\Bind;

/** Runs a transport's check. A seam, so a test can give the answer without a provider. */
#[Bind(TransportMailVerifier::class)]
interface MailVerifier
{
    public function verify(MailTransport $transport, Closure $value, Closure $secret, string $fromAddress, int $timeout): TransportVerification;
}
