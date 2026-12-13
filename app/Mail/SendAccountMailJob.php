<?php

namespace App\Mail;

use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * ACC-1: sends ONE customer-account mail (verification, reset link, ...). Unlike the order confirmation (whose content is read from the order, so the queue
 * payload holds only an id), these mails carry a one-time link: the link, the address and the locale travel in the job, so the payload is ENCRYPTED
 * (ShouldBeEncrypted) and never written to mail_log or the logs.
 *
 * MAIL-1: the mail has a `mail_log` row (template, MASKED recipient, status, error; never the link, the subject or the payload) so a failure can be seen.
 * The row only records: it does not decide whether the mail is sent. The text is rendered here, through the same TemplateRenderer / sanitizer / MailConfigurator /
 * RenderedMailable as every other mail of the shop. Nothing in this class logs an address or a link: a failure is described by MailErrors::describe() (URLs and
 * addresses scrubbed).
 *
 * After deploying a change to this class, `php artisan queue:restart` is required (CLAUDE.md).
 */
final class SendAccountMailJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    /**
     * ACC-4d: extra plain-text values of the template (`privacy.confirm`: request_type, valid_days). NOT a promoted/readonly property on purpose: a job queued BEFORE this
     * property existed unserialises with the default `[]` (a promoted property would stay uninitialised and fail).
     *
     * @var array<string, string>
     */
    public array $scalars = [];

    /** The `mail_log` row of this mail; not promoted, so a job queued before it existed still unserialises (null = no row). */
    public ?int $mailLogId = null;

    /**
     * @param  array<string, array{url: string, label: string}>  $links  block name => the absolute URL and the `mail.account.*` label key
     * @param  array<string, string>  $scalars  more plain-text values for the template (the shop name is always added)
     */
    public function __construct(
        public readonly string $templateKey,
        public readonly string $email,
        public readonly string $locale,
        public readonly array $links = [],
        string $queue = 'mail-transactional',
        array $scalars = [],
        ?int $mailLogId = null,
    ) {
        $this->scalars = $scalars;
        $this->mailLogId = $mailLogId;
        $this->onQueue($queue);
    }

    public function handle(MailTemplates $templates, TemplateRenderer $renderer, MailConfigurator $configurator): void
    {
        $recipient = MailHeader::address($this->email);

        if ($recipient === null) {
            Log::warning('mail.account_invalid_recipient', ['template' => $this->templateKey]);
            $this->record(static fn (MailLog $log, int $id) => $log->markSkipped($id, 'invalid_recipient'));

            return;
        }

        // queued -> sending. The answer is ignored on purpose: unlike an order mail, the row never stops a send.
        $this->record(static fn (MailLog $log, int $id) => $log->claim($id));

        try {
            $definition = $templates->get($this->templateKey);
            $blocks = [];

            foreach ($this->links as $name => $link) {
                $blocks[$name] = MailBlocks::link($link['url'], (string) __('mail.account.'.$link['label'], [], $this->locale), $this->locale);
            }

            $rendered = $renderer->render($definition, $this->locale, ['shop_name' => MailHeader::clean((string) \App\Settings\ShopName::current(), 80)] + $this->scalars, $blocks);
            $sender = $configurator->apply($definition->sender);

            Mail::mailer($sender->mailer)->to($recipient)->send(new RenderedMailable($rendered, $sender));

            $this->record(static fn (MailLog $log, int $id) => $log->markSent($id, null));
        } catch (Throwable $e) {
            // sanitise() on top of describe(): a `token=...` left without its URL goes too.
            $description = MailErrors::sanitise(MailErrors::describe($e), max: 255);

            if (MailErrors::isPermanent($e)) {
                $this->record(static fn (MailLog $log, int $id) => $log->markFailed($id, $description));
                Log::warning('mail.account_send_failed_permanently', ['template' => $this->templateKey, 'reason' => $description]);

                return;
            }

            $this->record(static fn (MailLog $log, int $id) => $log->markRetryable($id, $description));

            // A fresh exception: the original (a transport's) is not re-serialised into failed_jobs with its trace.
            throw new RuntimeException($description);
        }
    }

    public function failed(Throwable $e): void
    {
        $description = MailErrors::sanitise(MailErrors::describe($e), max: 255);

        $this->record(static fn (MailLog $log, int $id) => $log->markFailed($id, $description));
        Log::warning('mail.account_send_failed', ['template' => $this->templateKey, 'reason' => $description]);
    }

    /** A write to the log must never fail the job: after a send that would send the mail twice. */
    private function record(Closure $write): void
    {
        if ($this->mailLogId === null) {
            return;
        }

        try {
            $write(app(MailLog::class), $this->mailLogId);
        } catch (Throwable $e) {
            Log::warning('mail.log_write_failed', ['mail_log_id' => $this->mailLogId, 'exception' => $e::class]);
        }
    }
}
