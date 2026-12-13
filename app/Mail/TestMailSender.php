<?php

namespace App\Mail;

use App\Mail\Transports\MailTransports;
use App\Settings\Contracts\SiteSettingsRepository;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The admin's "Send test email" (mail-design.md §2): SYNCHRONOUS, 10-second network timeout, through MailConfigurator
 * exactly like a real mail, never queued, never written to `mail_log` (so Needs-attention can never count a test as
 * a failed order mail). The result says what really happened: sent, only recorded (log / array), taken by the test
 * sandbox, or failed with the transport's real error text, sanitised.
 */
final class TestMailSender
{
    public const TIMEOUT_SECONDS = 10;

    public function __construct(
        private readonly MailConfigurator $configurator,
        private readonly SiteSettingsRepository $settings,
        private readonly MailTransports $transports,
    ) {
    }

    public function send(string $to): TestSendResult
    {
        $recipient = MailHeader::address($to);

        if ($recipient === null) {
            return new TestSendResult(TestSendResult::FAILED, __('mail.validation.address'));
        }

        try {
            $sender = $this->configurator->apply('transactional', self::TIMEOUT_SECONDS);
            $subject = MailHeader::clean(__('mail.test_email.subject'), 180);
            $body = __('mail.test_email.body');
            $rendered = new RenderedMail($subject, '<p>'.e($body).'</p>', $body);

            Mail::mailer($sender->mailer)->to($recipient)->send(new RenderedMailable($rendered, $sender));

            return new TestSendResult(match (true) {
                $sender->mailer === MailConfigurator::SANDBOX_MAILER => TestSendResult::SANDBOX,
                MailConfigurator::recordsOnly($sender->mailer) => TestSendResult::RECORDED,
                default => TestSendResult::SENT,
            });
        } catch (Throwable $e) {
            // The secrets decrypted for this very send, and the identities a transport names (the SMTP username), are removed from the text.
            $secrets = $this->configurator->revealedSecrets();

            foreach ($this->transports->all() as $transport) {
                foreach ($transport->scrubbedSettings() as $key) {
                    $secrets[] = (string) $this->settings->get($key);
                }
            }

            // A configuration error is our own plain sentence: no class name in front of it.
            $text = $e instanceof MailConfigurationException ? $e->getMessage() : MailErrors::describe($e);

            return new TestSendResult(TestSendResult::FAILED, MailErrors::sanitise($text, $secrets));
        }
    }
}
