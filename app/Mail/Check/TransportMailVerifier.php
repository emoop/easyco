<?php

namespace App\Mail\Check;

use App\Mail\Transports\MailTransport;
use Closure;

final class TransportMailVerifier implements MailVerifier
{
    public function verify(MailTransport $transport, Closure $value, Closure $secret, string $fromAddress, int $timeout): TransportVerification
    {
        return $transport->verify($value, $secret, $fromAddress, $timeout);
    }
}
