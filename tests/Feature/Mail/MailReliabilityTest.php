<?php

namespace Tests\Feature\Mail;

use App\Mail\AccountMails;
use App\Mail\MailTemplates;
use App\Mail\SendAccountMailJob;
use App\Mail\SendAdminAlarmJob;
use App\Mail\SendMailJob;
use App\Security\Lockout\AdminLoginLockout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/** MAIL-1: the admin alarm leaves the login request, and an account mail leaves a trace without its link. */
class MailReliabilityTest extends TestCase
{
    use ActsAsMailStaff;
    use RefreshDatabase;

    private const TOKEN = 'reset-token-must-not-be-stored';

    /** A mailer whose every send fails with this exception code (5xx = permanent, 0 = transient). */
    private function failingMailer(int $code): void
    {
        config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);
        Mail::extend('failing', fn () => new class($code) extends AbstractTransport {
            public function __construct(private readonly int $reply)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Refused buyer@example.net at https://shop.test/account/reset?token=reset-token-must-not-be-stored', $this->reply);
            }

            public function __toString(): string
            {
                return 'failing://';
            }
        });
    }

    /** @return object every column of the only row */
    private function onlyRow(): object
    {
        $rows = DB::table('mail_log')->get();
        $this->assertCount(1, $rows);

        return $rows->first();
    }

    private function assertNoLink(object $row): void
    {
        $stored = (string) json_encode($row);

        foreach ([self::TOKEN, 'account/reset', 'buyer@example.net', 'signature='] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
    }

    public function test_an_account_mail_has_a_row_with_a_masked_recipient_and_no_link(): void
    {
        app(AccountMails::class)->passwordReset('buyer@example.net', self::TOKEN);

        $row = $this->onlyRow();
        $this->assertSame([MailTemplates::ACCOUNT_PASSWORD_RESET, 'sent', 'b***@example.net', null], [$row->template_key, $row->status, $row->to_email, $row->subject]);
        $this->assertNotNull($row->sent_at);
        $this->assertNoLink($row);
    }

    public function test_a_permanently_refused_account_mail_is_recorded_as_failed_without_the_link_or_the_address(): void
    {
        $this->failingMailer(550);

        app(AccountMails::class)->passwordReset('buyer@example.net', self::TOKEN);

        $row = $this->onlyRow();
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('Refused', (string) $row->last_error);
        $this->assertNoLink($row);
    }

    public function test_a_transient_failure_keeps_the_row_queued_and_the_last_attempt_marks_it_failed(): void
    {
        $this->failingMailer(0);
        Queue::fake();
        app(AccountMails::class)->passwordReset('buyer@example.net', self::TOKEN);
        $job = Queue::pushed(SendAccountMailJob::class)->first();
        $this->assertSame('queued', $this->onlyRow()->status);

        try {
            app()->call([$job, 'handle']);
            $this->fail('a transient failure is retried');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }

        $row = $this->onlyRow();
        $this->assertSame(['queued', 1], [$row->status, (int) $row->attempts]);
        $this->assertNotNull($row->last_error);
        $this->assertNoLink($row);

        $job->failed(new RuntimeException('gave up'));
        $this->assertSame('failed', $this->onlyRow()->status);
    }

    /** ★ MAIL-1.1: a row of an account mail has no content, so the job that sends from the log leaves it alone */
    public function test_an_account_row_is_never_sent_from_the_mail_log(): void
    {
        Queue::fake();
        app(AccountMails::class)->passwordReset('buyer@example.net', self::TOKEN);
        app(AccountMails::class)->privacyConfirmation('buyer@example.net', 'export', 'https://shop.test/account/privacy/confirm?id=1', 3);
        DB::table('mail_log')->where('template_key', MailTemplates::PRIVACY_CONFIRM)->update(['status' => 'failed']);
        $before = DB::table('mail_log')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        $this->assertCount(2, $before);
        Mail::fake();

        foreach ($before as $row) {
            app()->call([new SendMailJob((int) $row['id']), 'handle']);
        }

        Mail::assertNothingSent();
        $this->assertSame($before, DB::table('mail_log')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all());
    }

    public function test_the_mail_to_a_forgotten_person_leaves_no_row(): void
    {
        app(AccountMails::class)->privacyErased('buyer@example.net');

        $this->assertSame(0, DB::table('mail_log')->count());
    }

    public function test_a_job_queued_before_the_rows_existed_still_sends_and_writes_nothing(): void
    {
        Mail::fake();

        app()->call([new SendAccountMailJob(MailTemplates::ACCOUNT_EMAIL_NOTICE, 'buyer@example.net', 'en'), 'handle']);

        Mail::assertSentCount(1);
        $this->assertSame(0, DB::table('mail_log')->count());
    }

    public function test_the_admin_alarm_is_queued_on_the_transactional_queue_not_sent_in_the_login_request(): void
    {
        Queue::fake();
        Mail::fake();
        $this->staffWithRole('Administrator', 'owner@shop.example');

        for ($i = 1; $i <= 20; $i++) {
            app(AdminLoginLockout::class)->recordFailure('owner@shop.example', "10.9.0.{$i}");
        }

        Mail::assertNothingSent();
        Queue::assertPushedOn('mail-transactional', SendAdminAlarmJob::class);
        Queue::assertPushed(SendAdminAlarmJob::class, fn (SendAdminAlarmJob $job): bool => $job->failures === 20
            && ! str_contains(serialize($job), 'owner@shop.example'));

        app()->call([Queue::pushed(SendAdminAlarmJob::class)->first(), 'handle']);
        Mail::assertSentCount(1);
    }
}
