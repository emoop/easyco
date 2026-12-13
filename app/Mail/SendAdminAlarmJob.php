<?php

namespace App\Mail;

use App\Settings\Contracts\SiteSettingsRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * MAIL-1: the «many failed admin logins» mail to the shop owner (App\Security\Lockout\AdminLoginAlarm), on the transactional queue instead of inside the login
 * request. The payload holds only numbers and a hashed reference; the recipient (the shop's reply-to, else the sender) is read when the job runs.
 *
 * After deploying a change to this class, `php artisan queue:restart` is required (CLAUDE.md).
 */
final class SendAdminAlarmJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(
        public readonly int $failures,
        public readonly int $minutes,
        public readonly string $reference,
        public readonly string $locale,
    ) {
        $this->onQueue('mail-transactional');
    }

    public function handle(MailConfigurator $configurator, SiteSettingsRepository $settings): void
    {
        try {
            $sender = $configurator->apply('transactional');
            $to = MailHeader::address((string) $settings->get('mail.reply_to')) ?? $sender->fromAddress;

            $subject = MailHeader::clean(__('security.alarm.subject', ['shop' => (string) config('app.name')], $this->locale), 180);
            $body = __('security.alarm.body', ['count' => $this->failures, 'minutes' => $this->minutes, 'ref' => $this->reference], $this->locale);

            Mail::mailer($sender->mailer)->to($to)->send(new RenderedMailable(new RenderedMail($subject, '<p>'.e($body).'</p>', $body), $sender));
        } catch (Throwable $e) {
            $description = MailErrors::describe($e);

            if (MailErrors::isPermanent($e)) {
                Log::error('The admin-login alarm mail could not be sent.', ['reason' => $description]);

                return;
            }

            // A fresh exception: the original (a transport's) is not re-serialised into failed_jobs with its trace.
            throw new RuntimeException($description);
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('The admin-login alarm mail could not be sent.', ['reason' => MailErrors::describe($e)]);
    }
}
