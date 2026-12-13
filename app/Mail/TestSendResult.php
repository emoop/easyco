<?php

namespace App\Mail;

/** What «send test email» really did. Only SENT means a real transport accepted the message. */
final class TestSendResult
{
    public const SENT = 'sent';

    /** A log or array mailer: written down, not sent. */
    public const RECORDED = 'recorded';

    /** The test deployment's Mailpit: not to the recipient. */
    public const SANDBOX = 'sandbox';

    public const FAILED = 'failed';

    public function __construct(
        public readonly string $status,
        public readonly ?string $error = null,
    ) {
    }
}
