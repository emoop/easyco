<?php

namespace Tests\Feature\Mail;

use App\Filament\Pages\Settings\MailSettings;
use App\Jobs\QueueHeartbeat;
use App\Models\ActivityLogModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** MAIL-1: what the merchant sees: one choice and one key, the check on save, the checklist and the test send. */
class MailSetupCheckPageTest extends TestCase
{
    use ActsAsMailStaff;
    use ProvidesMailAnswers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.locale' => 'bg']);
        app()->setLocale('bg');
        $this->actAsPanelAdministrator('owner@shop.example');

        // MAIL-1.2: every test here starts with no worker heartbeat, whatever ran before it
        Cache::store('database')->forget('queue.heartbeat');
    }

    /** One request carrying the typed key AND the save call, exactly like the browser sends it. */
    private function save(string $provider, string $key = self::API_KEY, array $form = [])
    {
        $component = Livewire::test(MailSettings::class)->fillForm($form + ['transport' => $provider, 'from_transactional_address' => 'orders@shop.example']);

        return $component->update(
            calls: [['method' => 'save', 'params' => [], 'path' => '']],
            updates: $key === '' ? [] : ['data.'.$provider.'_api_key' => $key],
        );
    }

    /** @return list<string> the lang keys of the saved checklist, ✓ lines prefixed with «+» and ⚠ lines with «!» */
    private function checklist(): array
    {
        $stored = json_decode((string) $this->stored('mail.check.last'), true);

        return array_map(static fn (array $line): string => ($line['ok'] ? '+' : '!').str_replace('mail.check.', '', $line['key']), $stored['lines'] ?? []);
    }

    /** @return array<string, array{0: string}> */
    public static function providers(): array
    {
        return ['brevo' => ['brevo'], 'mailersend' => ['mailersend']];
    }

    public function test_brevo_is_preselected_and_smtp_and_env_are_offered_only_under_more(): void
    {
        $component = Livewire::test(MailSettings::class);

        $this->assertSame('brevo', $component->get('data.transport'));
        $component->assertSee('Още')->assertSee('Изпращай през SMTP')->assertSee('Къде да намеря ключа')
            ->assertSee('https://app.brevo.com/settings/keys/api', false)
            ->assertSee('Пощата не е настроена: писмата не излизат от сървъра.')
            ->assertDontSee('SMTP сървър');

        $component->call('chooseTransport', 'smtp')->assertSee('SMTP сървър');
        $this->assertSame('smtp', $component->get('data.transport'));

        $component->call('chooseTransport', 'mailersend')->assertSee('https://www.mailersend.com/help/managing-api-tokens', false);
        $component->call('chooseTransport', 'carrier-pigeon');
        $this->assertSame('mailersend', $component->get('data.transport'));
    }

    public function test_a_saved_server_setting_stays_selected_and_is_stored_as_an_empty_transport(): void
    {
        Livewire::test(MailSettings::class)->call('chooseTransport', 'env')->call('save')->assertHasNoFormErrors();

        $this->assertNull($this->stored('mail.transport'), 'env is still an empty mail.transport');
        $this->assertSame('env', Livewire::test(MailSettings::class)->get('data.transport'));
    }

    #[DataProvider('providers')]
    public function test_an_accepted_key_is_saved_encrypted_with_the_checklist(string $provider): void
    {
        config(['mail.from.address' => 'hello@example.com']);
        $this->fakeProviderApi(self::provider($provider));
        (new QueueHeartbeat())->handle();

        $component = $this->save($provider);
        $component->assertHasNoFormErrors()->assertNotified('Настройките на пощата са запазени');

        $this->assertSame($provider, $this->stored('mail.transport'));
        $this->assertSame(self::API_KEY, Crypt::decryptString((string) $this->stored('mail.'.$provider.'.api_key')));
        $this->assertSame(['+delivery_through', '+sender_verified', '!spf_missing', $provider === 'brevo' ? '!dkim_missing' : '!dkim_missing', '+queue_alive'], $this->checklist());

        $component->assertSee('Последна проверка:')->assertSee('✓ Изпращачът orders@shop.example е потвърден', false)
            ->assertSee('⚠ Писмата може да отиват в спам', false);
    }

    #[DataProvider('providers')]
    public function test_warnings_never_stop_the_save(string $provider): void
    {
        $this->fakeProviderApi(self::provider($provider, verified: false));

        $this->save($provider)->assertHasNoFormErrors();

        $this->assertSame($provider, $this->stored('mail.transport'));
        $this->assertContains('!sender_unverified', $this->checklist());
        $this->assertContains('!queue_stale', $this->checklist());
        Livewire::test(MailSettings::class)
            ->assertSee('Потвърди изпращача orders@shop.example в '.($provider === 'brevo' ? 'Brevo' : 'MailerSend').'.')
            ->assertSee('Опашката не работи: писмата чакат и няма да тръгнат.');
    }

    public function test_dns_records_that_are_seen_turn_the_lines_green_and_missing_ones_are_named_exactly(): void
    {
        $this->fakeProviderApi(self::provider('mailersend'));

        $this->save('mailersend');
        $shown = Livewire::test(MailSettings::class);
        $shown->assertSee('include:_spf.mailersend.net')
            ->assertSee('CNAME ms1._domainkey.shop.example → ms1._domainkey.mailersend.net')
            ->assertSee('CNAME ms2._domainkey.shop.example → ms2._domainkey.mailersend.net');

        $this->fakeDns([
            'shop.example' => ['v=spf1 include:_spf.mailersend.net ~all'],
            'ms1._domainkey.shop.example' => ['CNAME:ms1._domainkey.mailersend.net'],
            'ms2._domainkey.shop.example' => ['CNAME:ms2._domainkey.mailersend.net'],
        ]);
        Livewire::test(MailSettings::class)->call('recheck');

        $this->assertContains('+spf_ok', $this->checklist());
        $this->assertContains('+dkim_ok', $this->checklist());
    }

    public function test_the_sender_fallback_address_is_always_a_warning(): void
    {
        config(['mail.from.address' => 'hello@example.com']);
        $this->fakeProviderApi(self::provider('brevo', domain: 'example.com'));

        $this->save('brevo', form: ['from_transactional_address' => '']);

        $this->assertContains('!sender_placeholder', $this->checklist());
        $this->assertNotContains('+sender_verified', $this->checklist());
    }

    /** @return array<string, array{0: string, 1: int|null, 2: string}> provider, status (null = timeout), expected message */
    public static function refusals(): array
    {
        return [
            'brevo 401' => ['brevo', 401, 'Ключът не е приет от Brevo. Копирай го отново от Brevo → SMTP & API → API Keys.'],
            'mailersend 401' => ['mailersend', 401, 'Ключът не е приет от MailerSend. Копирай го отново от MailerSend → Developer Tools → API tokens.'],
            'brevo timeout' => ['brevo', null, 'Не успях да се свържа с Brevo. Провери интернет връзката на сървъра.'],
            'mailersend timeout' => ['mailersend', null, 'Не успях да се свържа с MailerSend. Провери интернет връзката на сървъра.'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_blocking_failure_saves_nothing_and_shows_one_plain_reason(string $provider, ?int $status, string $message): void
    {
        $this->fakeProviderApi($status === null ? static fn () => self::timedOut() : self::provider($provider, status: $status));

        $component = $this->save($provider, form: ['reply_to' => 'info@shop.example', 'domain_confirmed' => true]);

        $this->assertSame($message, $component->get('checkFailure'));
        $component->assertSee($message)->assertNotified('Нищо не е записано');

        foreach (['mail.transport', 'mail.'.$provider.'.api_key', 'mail.from.transactional.address', 'mail.reply_to', 'mail.sender.domain_confirmed', 'mail.check.last'] as $key) {
            $this->assertNull($this->stored($key), $key);
        }

        $this->assertSame(0, ActivityLogModel::where('field', 'like', 'mail.%')->count());
        $this->assertNull($component->get('data.'.$provider.'_api_key'), 'the typed key does not stay in the page');
        $this->assertStringNotContainsString(self::API_KEY, $component->html());
    }

    public function test_saving_without_any_key_asks_for_it(): void
    {
        $component = $this->save('brevo', key: '');

        $this->assertSame('Въведи ключа от Brevo.', $component->get('checkFailure'));
        $this->assertNull($this->stored('mail.transport'));
    }

    public function test_an_empty_key_field_checks_and_keeps_the_stored_key(): void
    {
        $this->storeSetting('mail.brevo.api_key', Crypt::encryptString(self::API_KEY));
        $before = $this->stored('mail.brevo.api_key');
        $api = $this->fakeProviderApi(self::provider('brevo'));

        $this->save('brevo', key: '')->assertHasNoFormErrors();

        $this->assertSame($before, $this->stored('mail.brevo.api_key'));
        $this->assertStringContainsString('api-key: '.self::API_KEY, implode("\n", $api->requests[0]['options']['headers']));
    }

    public function test_an_smtp_refusal_saves_nothing(): void
    {
        $this->fakeSmtpServer(static fn () => throw new \Symfony\Component\Mailer\Exception\TransportException('Connection to "smtp.provider.example:587" timed out.'));

        $component = Livewire::test(MailSettings::class)->call('chooseTransport', 'smtp')
            ->fillForm(['smtp_host' => 'smtp.provider.example', 'smtp_port' => '587', 'smtp_encryption' => 'tls'])
            ->call('save');

        $this->assertSame('Сървърът не може да се свърже на порт 587. Възможно е хостингът да блокира порта. Опитай порт 2525, ако доставчикът го поддържа, или използвай доставчик с ключ.', $component->get('checkFailure'));
        $this->assertNull($this->stored('mail.transport'));
        $this->assertNull($this->stored('mail.smtp.host'));
    }

    public function test_the_sandbox_wins_and_the_checklist_says_nothing_leaves_while_the_key_is_still_checked(): void
    {
        config(['easyco.mail_sandbox.enabled' => true]);
        $api = $this->fakeProviderApi(self::provider('brevo'));

        $this->save('brevo')->assertHasNoFormErrors();

        $this->assertNotSame([], $api->requests, 'the key is checked at the provider even on a test copy');
        $this->assertContains('!delivery_sandbox', $this->checklist());
        Livewire::test(MailSettings::class)->assertSee('Писмата не излизат от сървъра: само се записват');
    }

    public function test_the_server_setting_with_a_log_mailer_is_a_warning(): void
    {
        config(['mail.default' => 'log']);

        Livewire::test(MailSettings::class)->call('chooseTransport', 'env')->call('save');

        $this->assertContains('!delivery_recorded', $this->checklist());
    }

    public function test_check_again_reruns_the_saved_setup_without_saving_anything(): void
    {
        $this->fakeProviderApi(self::provider('brevo'));
        $this->save('brevo');
        $settingsBefore = [$this->stored('mail.transport'), $this->stored('mail.brevo.api_key'), $this->stored('mail.from.transactional.address')];

        $this->fakeProviderApi(self::provider('brevo', status: 401));
        Carbon::setTestNow(Carbon::now()->addHour());
        $component = Livewire::test(MailSettings::class)->fillForm(['from_transactional_address' => 'unsaved@other.example'])->call('recheck');

        $this->assertSame('!key_rejected', $this->checklist()[0]);
        $this->assertSame($settingsBefore, [$this->stored('mail.transport'), $this->stored('mail.brevo.api_key'), $this->stored('mail.from.transactional.address')]);
        $this->assertEqualsWithDelta(now()->getTimestamp(), json_decode((string) $this->stored('mail.check.last'), true)['at'], 2);
        $component->assertSee('Ключът не е приет от Brevo.');
    }

    public function test_the_heartbeat_is_stale_after_six_minutes(): void
    {
        $this->assertFalse(QueueHeartbeat::isAlive());

        (new QueueHeartbeat())->handle();
        $this->assertTrue(QueueHeartbeat::isAlive());

        Carbon::setTestNow(Carbon::now()->addSeconds(QueueHeartbeat::STALE_AFTER_SECONDS + 1));
        $this->assertFalse(QueueHeartbeat::isAlive());
    }

    public function test_the_remove_button_clears_the_stored_key(): void
    {
        $this->storeSetting('mail.brevo.api_key', Crypt::encryptString(self::API_KEY));
        $this->storeSetting('mail.transport', 'brevo');

        Livewire::test(MailSettings::class)->assertSee('Премахни запазения ключ')->call('removeSecret', 'brevo')->assertNotified('Запазеният ключ е премахнат');

        $this->assertNull($this->stored('mail.brevo.api_key'));
    }

    public function test_the_status_counts_the_mails_of_the_last_24_hours(): void
    {
        $row = static fn (string $status, Carbon $at): array => [
            'template_key' => 'order.confirmation', 'idempotency_key' => uniqid('', true), 'category' => 'transactional', 'to_email' => 'a***@example.com', 'locale' => 'bg',
            'status' => $status, 'attempts' => 1, 'queued_at' => $at, 'sent_at' => $status === 'sent' ? $at : null, 'created_at' => $at, 'updated_at' => $at,
        ];
        DB::table('mail_log')->insert([$row('sent', now()), $row('sent', now()), $row('failed', now()), $row('sent', now()->subDays(2)), $row('failed', now()->subDays(2))]);

        Livewire::test(MailSettings::class)->assertSee('Последните 24 часа: изпратени 2, неуспешни 1.');
    }

    // ---- «Изпрати тестов имейл» -----------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string}> the env mailer, the message */
    public static function recordingMailers(): array
    {
        return ['log' => ['log', 'Писмото само се записа в журнала, не е изпратено.'], 'array' => ['array', 'Писмото само се записа в журнала, не е изпратено.']];
    }

    #[DataProvider('recordingMailers')]
    public function test_a_test_send_that_only_records_is_a_warning_not_a_success(string $mailer, string $message): void
    {
        config(['mail.default' => $mailer, 'mail.mailers.log.channel' => 'null']);

        $component = Livewire::test(MailSettings::class)->call('sendTestEmail');

        $this->assertFalse($component->get('testOk'));
        $this->assertSame('warn', $component->get('testStatus'));
        $this->assertSame($message, $component->get('testResult'));
        $component->assertSee('⚠', false);
    }

    public function test_a_test_send_into_the_sandbox_says_where_it_went(): void
    {
        config(['easyco.mail_sandbox.enabled' => true]);
        Mail::fake();

        $component = Livewire::test(MailSettings::class)->call('sendTestEmail');

        $this->assertSame('warn', $component->get('testStatus'));
        $this->assertSame('Писмото отиде в тестовата пощенска кутия (Mailpit), не до получателя.', $component->get('testResult'));
    }

    #[DataProvider('providers')]
    public function test_a_test_send_is_green_only_when_the_provider_accepted_it(string $provider): void
    {
        $this->storeSetting('mail.transport', $provider);
        $this->storeSetting('mail.'.$provider.'.api_key', Crypt::encryptString(self::API_KEY));
        $api = $this->fakeProviderApi(self::provider($provider));

        $component = Livewire::test(MailSettings::class)->call('sendTestEmail');
        $this->assertSame('ok', $component->get('testStatus'));
        $this->assertTrue($component->get('testOk'));
        $this->assertSame([10], $api->timeouts);

        $this->fakeProviderApi(static fn () => self::reply(['message' => 'Unauthenticated for '.self::API_KEY], 401));
        $component = Livewire::test(MailSettings::class)->call('sendTestEmail');
        $this->assertSame('fail', $component->get('testStatus'));
        $this->assertStringContainsString('Unauthenticated', (string) $component->get('testResult'));
        $this->assertStringNotContainsString(self::API_KEY, (string) $component->get('testResult'));
        $this->assertStringNotContainsString(self::API_KEY, $component->html());
    }

    // ---- the keys never leak --------------------------------------------------------------------------------------------------------------

    #[DataProvider('providers')]
    public function test_an_api_key_never_appears_in_html_snapshot_journal_log_or_stored_check(string $provider): void
    {
        $this->storeSetting('admin.activity_log_enabled', '1');
        $logFile = storage_path('logs/laravel.log');
        clearstatcache(true, $logFile);
        $logFrom = is_file($logFile) ? (int) filesize($logFile) : 0;
        Log::spy();
        $this->fakeProviderApi(self::provider($provider));

        $component = $this->save($provider);
        $component->assertHasNoFormErrors();

        $snapshot = static fn (): string => (string) json_encode(\Livewire\invade($component)->lastState->getSnapshot());
        $this->assertStringNotContainsString(self::API_KEY, $component->html());
        $this->assertStringNotContainsString(self::API_KEY, $snapshot());
        $this->assertNull($component->get('data.'.$provider.'_api_key'));
        $this->assertStringNotContainsString(self::API_KEY, (string) $this->stored('mail.check.last'));
        $this->assertStringNotContainsString(self::API_KEY, (string) $this->stored('mail.'.$provider.'.api_key'));

        $this->assertTrue(ActivityLogModel::where('field', 'mail.'.$provider.'.api_key')->where('new_value', 'changed')->whereNull('old_value')->exists());

        foreach (ActivityLogModel::all() as $row) {
            $this->assertStringNotContainsString(self::API_KEY, (string) json_encode($row->getAttributes()));
        }

        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
        clearstatcache(true, $logFile);

        if (is_file($logFile)) {
            $this->assertStringNotContainsString(self::API_KEY, (string) file_get_contents($logFile, offset: min($logFrom, (int) filesize($logFile))));
        }

        $component->call('$refresh');
        $this->assertStringNotContainsString(self::API_KEY, $component->html());
        $this->assertStringNotContainsString(self::API_KEY, $snapshot());
    }
}
