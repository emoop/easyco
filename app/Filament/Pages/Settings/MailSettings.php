<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Concerns\AuthorizesViaStaffPermission;
use App\Filament\NavigationGroup;
use App\Filament\Support\HelpLink;
use App\Mail\Check\LastMailCheck;
use App\Mail\Check\MailCheckResult;
use App\Mail\Check\MailSetupCheck;
use App\Mail\Dns\DnsChecker;
use App\Mail\MailConfigurator;
use App\Mail\MailHeader;
use App\Mail\MailLog;
use App\Mail\QueueHealth;
use App\Mail\SenderIdentity;
use App\Mail\TestMailSender;
use App\Mail\TestSendResult;
use App\Mail\Transports\ApiMailTransport;
use App\Mail\Transports\MailTransport;
use App\Mail\Transports\MailTransports;
use App\Mail\Transports\TransportField;
use App\Rules\PlainText;
use App\Services\ActivityLogger;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Support\StoreDateTime;
use BackedEnum;
use Carbon\CarbonInterval;
use EasyCo\Staff\Enums\Permission;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * "Mail" (mail-design.md §2, §3, §4, stage M2): how the shop sends email. Permission settings_manage, same shape as
 * BankTransferSettings (SiteSettingsRepository, one Save).
 *
 * NOTHING HERE IS ON A CUSTOMER PATH: the page only writes `mail.*` settings; the checkout never reads them (the
 * queued job does, through MailConfigurator, inside the worker).
 *
 * MAIL-1: the merchant sees ONE choice and ONE key field. Save first runs the setup check (App\Mail\Check\MailSetupCheck): a refused key or login stops the save
 * with one plain reason; everything else is saved and shown as a ✓ / ⚠ checklist. SMTP and the server setting sit under «Още».
 *
 * SECRETS: every transport's secret (API key, SMTP password) is WRITE-ONLY. It is stored with Crypt::encryptString, never
 * filled into the form, never rendered, and removed from the Livewire state in dehydrate() so it is not carried in
 * the page snapshot (the typed value reaches the server only inside the request that saves it). An empty submit
 * keeps the stored value; "Remove saved key / password" deletes it. An unreadable stored value (APP_KEY changed) is shown as
 * "re-enter the password", never thrown. The activity journal records that a field "changed", never a value.
 *
 * EVERY public method re-checks settings_manage itself: Livewire lets a browser call any public method, so hiding a
 * button or the navigation entry is not authorisation.
 *
 * The transport fields come from the MailTransports registry (App\Mail\Transports): an API provider is one more entry
 * there, this page renders whatever fields it declares.
 */
class MailSettings extends Page
{
    use ServerSideValidation;
    use AuthorizesViaStaffPermission;

    /** @var array<string, mixed> */
    public ?array $data = [];

    /** The result of the last "Send test email": text is already sanitised. */
    public ?string $testResult = null;

    public bool $testOk = false;

    /** ok | warn | fail: the icon of the test result (a mail only written to the log, or caught by the sandbox, is not ok). */
    public ?string $testStatus = null;

    /** Why the last save (nothing was written) was refused. */
    public ?string $checkFailure = null;

    /** @var list<array{domain: string, check: string, status: string}> */
    public array $dnsResults = [];

    public ?string $dnsMessage = null;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-envelope';

    private const TRANSPORT_KEY = 'mail.transport';

    /** Plain form field => the site_settings key it is stored under. The transport fields come from the registry. */
    private const KEYS = [
        'from_transactional_address' => 'mail.from.transactional.address',
        'from_transactional_name' => 'mail.from.transactional.name',
        'from_marketing_address' => 'mail.from.marketing.address',
        'from_marketing_name' => 'mail.from.marketing.name',
        'reply_to' => 'mail.reply_to',
        'dns_include' => 'mail.dns.include',
        'dns_selector' => 'mail.dns.selector',
    ];

    private const DOMAIN_CONFIRMED = 'mail.sender.domain_confirmed';

    /** '1' once the merchant saved «server setting»: `mail.transport` stays empty for it, and the page must not preselect a provider again. */
    private const ENV_CHOSEN = 'mail.transport_env_chosen';

    /** @var array<string, string> request-lifetime memo of secretState() */
    private array $secretStates = [];

    /** @var array<string, array{pending: int, oldest_age_seconds: ?int}>|null */
    private ?array $queueSnapshot = null;

    private bool $queueLoaded = false;

    public function getTitle(): string
    {
        return __('mail.page.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('mail.page.navigation_label');
    }

    public static function getNavigationGroup(): NavigationGroup
    {
        return NavigationGroup::ADMIN;
    }

    public static function getNavigationSort(): ?int
    {
        return 32;
    }

    protected static function accessPermission(): ?Permission
    {
        return Permission::SETTINGS_MANAGE;
    }

    public static function canAccess(): bool
    {
        return static::staffCanForAction(static::accessPermission());
    }

    private function guard(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function mount(): void
    {
        $this->guard();

        $settings = app(SiteSettingsRepository::class);
        $transports = app(MailTransports::class);
        $stored = trim((string) $settings->get(self::TRANSPORT_KEY));

        $data = ['transport' => match (true) {
            $transports->find($stored) !== null => $stored,
            $stored !== '' || $settings->get(self::ENV_CHOSEN) === '1' => MailTransports::ENV,
            default => MailTransports::DEFAULT,
        }];

        foreach ($transports->all() as $transport) {
            foreach ($transport->fields() as $field) {
                // A secret is NEVER filled into the form.
                $data[$field->name] = $field->isSecret() ? null : ($settings->get($field->settingKey) ?? $field->default);
            }
        }

        foreach (self::KEYS as $name => $key) {
            $data[$name] = $settings->get($key);
        }

        $data['domain_confirmed'] = $settings->get(self::DOMAIN_CONFIRMED) === '1';
        $data['test_recipient'] = $this->staffEmail();

        $this->form->fill($data);
    }

    /** Livewire lifecycle hook: runs before the snapshot is built, so a typed secret never rides in it. */
    public function dehydrate(): void
    {
        foreach ($this->secretFieldNames() as $name) {
            if (is_array($this->data) && array_key_exists($name, $this->data)) {
                $this->data[$name] = null;
            }
        }
    }

    public function form(Schema $schema): Schema
    {
        $transports = app(MailTransports::class);

        $transportComponents = [
            Text::make(fn (): HtmlString => new HtmlString('<strong>✗ '.e((string) $this->checkFailure).'</strong>'))
                ->visible(fn (): bool => $this->checkFailure !== null),
            Select::make('transport')
                ->label(__('mail.transport.label'))
                ->helperText(__('mail.transport.help'))
                // The providers; SMTP and the server setting are listed only once chosen (under «Още»).
                ->options(fn (Get $get): array => $this->transportOptions((string) $get('transport')))
                ->native(false)
                ->selectablePlaceholder(false)
                ->live()
                ->required(),
        ];

        foreach ($transports->all() as $transport) {
            if ($transport instanceof ApiMailTransport) {
                $transportComponents[] = Text::make(fn (): HtmlString => $this->keyHelpHtml($transport))
                    ->visible(fn (Get $get): bool => $get('transport') === $transport->key());
            }

            foreach ($transport->fields() as $field) {
                $transportComponents[] = $this->fieldComponent($transport, $field);
            }
        }

        $removeActions = [];

        foreach ($transports->all() as $transport) {
            foreach ($transport->fields() as $field) {
                if ($field->isSecret()) {
                    $removeActions[] = Action::make('removeSecret_'.$transport->key())
                        ->label(__('mail.secret.'.$transport->secretNoun().'.remove'))
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription(__('mail.secret.'.$transport->secretNoun().'.remove_confirm'))
                        ->visible(fn (Get $get): bool => $get('transport') === $transport->key() && $this->secretState($field->settingKey) !== 'none')
                        ->action(fn () => $this->removeSecret($transport->key()));
                }
            }
        }

        $transportComponents[] = Actions::make($removeActions)->key('secret-actions');

        $transportComponents[] = Section::make(__('mail.transport.more'))
            ->collapsed()
            ->schema([
                Actions::make([
                    Action::make('useSmtp')
                        ->label(__('mail.transport.use_smtp'))
                        ->color('gray')
                        ->action(fn () => $this->chooseTransport('smtp')),
                    Action::make('useEnv')
                        ->label(__('mail.transport.use_env'))
                        ->color('gray')
                        ->action(fn () => $this->chooseTransport(MailTransports::ENV)),
                ])->key('other-transport-actions'),
            ]);

        return $schema
            ->components([
                Text::make(__('mail.page.intro')),
                HelpLink::component('mail_settings', 'mail'),

                Section::make(__('mail.page.section_status'))
                    ->schema([
                        Text::make(fn (): HtmlString => $this->statusHtml()),
                    ]),

                Section::make(__('mail.page.section_check'))
                    ->schema([
                        Text::make(fn (): HtmlString => $this->checkHtml()),
                        Actions::make([
                            Action::make('recheck')
                                ->label(__('mail.check.again'))
                                ->color('gray')
                                ->action(fn () => $this->recheck()),
                        ])->key('check-actions'),
                    ]),

                Section::make(__('mail.page.section_transport'))->schema($transportComponents),

                Section::make(__('mail.page.section_sender'))
                    ->schema([
                        Text::make(__('mail.sender.help')),
                        TextInput::make('from_transactional_address')
                            ->label(__('mail.sender.transactional_address'))
                            ->maxLength(254)
                            ->rules([SenderIdentity::addressRule()]),
                        TextInput::make('from_transactional_name')
                            ->label(__('mail.sender.transactional_name'))
                            ->maxLength(SenderIdentity::MAX_NAME * 4)
                            ->rules([SenderIdentity::nameRule()]),
                        TextInput::make('from_marketing_address')
                            ->label(__('mail.sender.marketing_address'))
                            ->maxLength(254)
                            ->rules([SenderIdentity::addressRule()]),
                        TextInput::make('from_marketing_name')
                            ->label(__('mail.sender.marketing_name'))
                            ->maxLength(SenderIdentity::MAX_NAME * 4)
                            ->rules([SenderIdentity::nameRule()]),
                        TextInput::make('reply_to')
                            ->label(__('mail.sender.reply_to'))
                            ->helperText(__('mail.sender.reply_to_help'))
                            ->maxLength(254)
                            ->rules([SenderIdentity::addressRule()]),
                        Toggle::make('domain_confirmed')
                            ->label(__('mail.sender.domain_confirmed'))
                            ->helperText(__('mail.sender.domain_confirmed_help')),
                    ]),

                Section::make(__('mail.page.section_test'))
                    ->schema([
                        TextInput::make('test_recipient')
                            ->label(__('mail.test.recipient'))
                            ->helperText(__('mail.test.recipient_help'))
                            ->maxLength(254),
                        Actions::make([
                            Action::make('sendTest')
                                ->label(__('mail.test.button'))
                                ->action(fn () => $this->sendTestEmail()),
                        ])->key('test-actions'),
                        Text::make(fn (): HtmlString => $this->testResultHtml())
                            ->visible(fn (): bool => $this->testResult !== null),
                    ]),

                Section::make(__('mail.page.section_dns'))
                    ->schema([
                        Text::make(__('mail.dns.help')),
                        TextInput::make('dns_include')
                            ->label(__('mail.dns.include'))
                            ->helperText(__('mail.dns.include_help'))
                            ->maxLength(253),
                        TextInput::make('dns_selector')
                            ->label(__('mail.dns.selector'))
                            ->helperText(__('mail.dns.selector_help'))
                            ->maxLength(100),
                        Actions::make([
                            Action::make('checkDns')
                                ->label(__('mail.dns.button'))
                                ->action(fn () => $this->checkDns()),
                        ])->key('dns-actions'),
                        Text::make(fn (): HtmlString => $this->dnsHtml())
                            ->visible(fn (): bool => $this->dnsResults !== [] || $this->dnsMessage !== null),
                    ]),

                Section::make(__('mail.page.section_queue'))
                    ->schema([
                        Text::make(fn (): HtmlString => $this->queueHtml()),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getFormContentComponent(),
        ]);
    }

    protected function getFormContentComponent(): Component
    {
        return static::withoutNativeValidation(Form::make([EmbeddedSchema::make('form')]))
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                Actions::make([
                    Action::make('save')
                        ->label(__('mail.page.save_label'))
                        ->submit('save'),
                ])->key('form-actions'),
            ]);
    }

    private function fieldComponent(MailTransport $transport, TransportField $field): Component
    {
        $visible = fn (Get $get): bool => $get('transport') === $transport->key();
        $label = __('mail.'.$field->label);

        if ($field->kind === TransportField::SELECT) {
            return Select::make($field->name)
                ->label($label)
                ->options(array_map(fn (string $key): string => __('mail.'.$key), $field->options))
                ->native(false)
                ->selectablePlaceholder(false)
                ->required($field->required)
                ->visible($visible);
        }

        if ($field->kind === TransportField::SECRET) {
            return TextInput::make($field->name)
                ->label($label)
                ->password()
                ->autocomplete('new-password')
                ->placeholder(fn (): ?string => $this->secretState($field->settingKey) === 'saved' ? __('mail.secret.'.$transport->secretNoun().'.saved') : null)
                ->helperText(fn (): string => __('mail.secret.'.$transport->secretNoun().'.help_'.$this->secretState($field->settingKey)))
                ->maxLength($field->max)
                ->rules(['nullable', 'not_regex:/[\x00-\x1F\x7F]/'])
                ->validationMessages(['not_regex' => __('mail.validation.'.($transport->secretNoun() === 'key' ? 'key_plain' : 'password_plain'))])
                ->visible($visible);
        }

        $input = TextInput::make($field->name)
            ->label($label)
            ->required($field->required)
            ->visible($visible);

        if ($field->kind === TransportField::NUMBER) {
            $input->numeric()->integer()->minValue($field->min)->maxValue($field->max);
        } else {
            $input->maxLength($field->max)->rules([new PlainText()]);
        }

        if ($field->rules !== []) {
            $input->rules($field->rules);
        }

        if ($field->name === 'smtp_host') {
            $input->helperText(__('mail.smtp.host_help'));
        }

        return $input;
    }

    public function save(): void
    {
        $this->guard();

        $this->checkFailure = null;
        $data = $this->form->getState();
        $settings = app(SiteSettingsRepository::class);
        $transports = app(MailTransports::class);
        $journal = app(ActivityLogger::class);
        $changed = [];

        $chosen = (string) ($data['transport'] ?? MailTransports::ENV);
        $selected = $transports->find($chosen);

        // What is about to be stored: the selected transport's fields (the others were hidden, so absent from the state) and the sender fields.
        $values = [];
        $typed = [];

        foreach ($selected?->fields() ?? [] as $field) {
            $value = $data[$field->name] ?? null;
            $value = is_scalar($value) ? trim((string) $value) : '';

            if ($field->isSecret()) {
                if ($value !== '') {
                    $typed[$field->settingKey] = $value;
                }

                continue;
            }

            if ($field->kind === TransportField::SELECT && ! array_key_exists($value, $field->options)) {
                $value = (string) $field->default;
            }

            $values[$field->settingKey] = $value;
        }

        foreach (self::KEYS as $name => $key) {
            $value = $data[$name] ?? null;
            $values[$key] = is_scalar($value) ? trim((string) $value) : '';
        }

        // THE CHECK, before anything is written: a refused key or login stops the save.
        $result = $this->runCheck($selected, $values, $typed);

        if ($result->failure !== null) {
            $this->checkFailure = $result->failureText();
            $this->forgetTypedSecrets();

            Notification::make()
                ->title(__('mail.check.saved_failed'))
                ->body($this->checkFailure)
                ->danger()
                ->send();

            return;
        }

        $write = function (string $key, ?string $value) use ($settings, &$changed): void {
            $old = $settings->get($key);
            $value = $value === null || $value === '' ? null : $value;

            if ($value === null) {
                $settings->forget($key);
            } else {
                $settings->set($key, $value);
            }

            if ($old !== $value) {
                $changed[] = $key;
            }
        };

        $write(self::TRANSPORT_KEY, $selected === null ? null : $selected->key());

        foreach ($values as $key => $value) {
            $write($key, $value);
        }

        // Write-only: empty keeps the stored value; a typed one replaces it, encrypted. The raw value goes nowhere else (not into $changed, not into the journal).
        foreach ($typed as $key => $secret) {
            $settings->set($key, Crypt::encryptString($secret));
            $changed[] = $key;
        }

        $write(self::DOMAIN_CONFIRMED, ! empty($data['domain_confirmed']) ? '1' : null);

        foreach ($changed as $key) {
            // The fact that it changed, never the value (the secrets are among these keys).
            $journal->logFieldChanged('mail_settings', 'mail', $key, null, 'changed');
        }

        // Not a setting a person typed: how the page remembers «server setting», and the check it just ran.
        if ($selected === null) {
            $settings->set(self::ENV_CHOSEN, '1');
        } else {
            $settings->forget(self::ENV_CHOSEN);
        }

        app(LastMailCheck::class)->put($result);

        $this->forgetTypedSecrets();
        $this->secretStates = [];

        Notification::make()
            ->title(__('mail.page.saved_notification'))
            ->success()
            ->send();
    }

    /** «Check again»: the SAVED setup, without saving anything but the result. */
    public function recheck(): void
    {
        $this->guard();

        $settings = app(SiteSettingsRepository::class);
        $transport = app(MailTransports::class)->find(trim((string) $settings->get(self::TRANSPORT_KEY)));

        $this->checkFailure = null;
        app(LastMailCheck::class)->put($this->runCheck($transport, [], []));
    }

    /** The two ways that are not a provider with a key (the buttons under «Още»). */
    public function chooseTransport(string $transport): void
    {
        $this->guard();

        if ($transport === MailTransports::ENV || app(MailTransports::class)->find($transport) !== null) {
            $this->data['transport'] = $transport;
        }
    }

    public function removeSecret(string $transport): void
    {
        $this->guard();

        $found = app(MailTransports::class)->find($transport);

        if ($found === null) {
            return;
        }

        $settings = app(SiteSettingsRepository::class);

        foreach ($found->fields() as $field) {
            if ($field->isSecret() && $settings->get($field->settingKey) !== null) {
                $settings->forget($field->settingKey);
                app(ActivityLogger::class)->logFieldChanged('mail_settings', 'mail', $field->settingKey, null, 'removed');
            }
        }

        $this->secretStates = [];

        Notification::make()
            ->title(__('mail.secret.'.$found->secretNoun().'.removed'))
            ->success()
            ->send();
    }

    /**
     * @param array<string, string> $values setting key => the value about to be stored; anything else is read from the store
     * @param array<string, string> $typed  setting key => a secret typed now
     */
    private function runCheck(?MailTransport $transport, array $values, array $typed): MailCheckResult
    {
        $settings = app(SiteSettingsRepository::class);

        $value = static function (string $key) use ($values, $settings): ?string {
            $found = trim((string) (array_key_exists($key, $values) ? $values[$key] : $settings->get($key)));

            return $found === '' ? null : $found;
        };

        $secret = app(MailConfigurator::class)->secretReader($typed, $transport?->secretNoun() ?? 'password');

        return app(MailSetupCheck::class)->run($transport, $value, $secret);
    }

    private function forgetTypedSecrets(): void
    {
        foreach ($this->secretFieldNames() as $name) {
            $this->data[$name] = null;
        }
    }

    public function sendTestEmail(): void
    {
        $this->guard();

        $recipient = MailHeader::address((string) ($this->data['test_recipient'] ?? ''));

        if ($recipient === null) {
            $this->setTestResult('fail', __('mail.test.invalid_address'));

            return;
        }

        // Another address than your own: at most one per minute per staff member.
        if (strcasecmp($recipient, $this->staffEmail()) !== 0) {
            $key = 'mail-test:'.(string) Filament::auth()->id();

            if (RateLimiter::tooManyAttempts($key, 1)) {
                $this->setTestResult('fail', __('mail.test.rate_limited', ['seconds' => RateLimiter::availableIn($key)]));

                return;
            }

            RateLimiter::hit($key, 60);
        }

        $result = app(TestMailSender::class)->send($recipient);

        match ($result->status) {
            TestSendResult::SENT => $this->setTestResult('ok', __('mail.test.success', ['to' => $recipient])),
            TestSendResult::RECORDED => $this->setTestResult('warn', __('mail.test.recorded')),
            TestSendResult::SANDBOX => $this->setTestResult('warn', __('mail.test.sandbox')),
            default => $this->setTestResult('fail', __('mail.test.failed', ['error' => (string) $result->error])),
        };
    }

    public function checkDns(): void
    {
        $this->guard();

        $this->dnsResults = [];
        $this->dnsMessage = null;

        try {
            $domains = [];

            foreach (['from_transactional_address', 'from_marketing_address'] as $field) {
                $domain = SenderIdentity::domainOf((string) ($this->data[$field] ?? ''));

                if ($domain !== null) {
                    $domains[$domain] = true;
                }
            }

            if ($domains === []) {
                $this->dnsMessage = __('mail.dns.no_domain');

                return;
            }

            $checker = app(DnsChecker::class);
            $include = (string) ($this->data['dns_include'] ?? '');
            $selector = (string) ($this->data['dns_selector'] ?? '');

            foreach (array_keys($domains) as $domain) {
                foreach ($checker->check($domain, $include, $selector) as $result) {
                    $this->dnsResults[] = ['domain' => $domain] + $result;
                }
            }
        } catch (Throwable) {
            $this->dnsResults = [];
            $this->dnsMessage = __('mail.dns.error');
        }
    }

    private function setTestResult(string $status, string $text): void
    {
        $this->testStatus = $status;
        $this->testOk = $status === 'ok';
        $this->testResult = $text;
    }

    /** @return array<string, string> */
    private function transportOptions(string $current): array
    {
        $options = [];

        foreach (app(MailTransports::class)->all() as $transport) {
            if ($transport instanceof ApiMailTransport || $transport->key() === $current) {
                $options[$transport->key()] = __('mail.'.$transport->label());
            }
        }

        if ($current === MailTransports::ENV) {
            $options[MailTransports::ENV] = __('mail.transport.env');
        }

        return $options;
    }

    /** «Where do I find the key», with a link to the provider's page. */
    private function keyHelpHtml(ApiMailTransport $transport): HtmlString
    {
        return new HtmlString(sprintf(
            '%s <a href="%s" target="_blank" rel="noopener noreferrer" style="text-decoration: underline">%s</a>. %s',
            e(__('mail.secret.find')),
            e($transport->keysUrl()),
            e(__('mail.'.$transport->key().'.where')),
            e(__('mail.'.$transport->key().'.hint')),
        ));
    }

    /** The last saved check, with its time. */
    private function checkHtml(): HtmlString
    {
        $result = app(LastMailCheck::class)->get();

        if ($result === null) {
            return new HtmlString(e(__('mail.check.none')));
        }

        $lines = [e(__('mail.check.at', ['time' => StoreDateTime::toLabelledStoreText(Carbon::createFromTimestamp($result->checkedAt))]))];

        foreach ($result->lines as $line) {
            $lines[] = ($line['ok'] ? '✓ ' : '⚠ ').e(__($line['key'], $line['params']));
        }

        return new HtmlString(implode('<br>', $lines));
    }

    private function staffEmail(): string
    {
        return (string) (Filament::auth()->user()?->email ?? '');
    }

    /** @return list<string> */
    private function secretFieldNames(): array
    {
        $names = [];

        foreach (app(MailTransports::class)->all() as $transport) {
            foreach ($transport->fields() as $field) {
                if ($field->isSecret()) {
                    $names[] = $field->name;
                }
            }
        }

        return $names;
    }

    /** none | saved | unreadable — decided inside MailConfigurator; the secret itself never reaches this class. */
    private function secretState(string $settingKey): string
    {
        return $this->secretStates[$settingKey] ??= app(MailConfigurator::class)->secretState($settingKey);
    }

    private function statusHtml(): HtmlString
    {
        $settings = app(SiteSettingsRepository::class);
        $lines = [];
        $stored = trim((string) $settings->get(self::TRANSPORT_KEY));
        $transport = app(MailTransports::class)->find($stored);

        if ($transport !== null) {
            $lines[] = $transport->statusLine(function (string $key) use ($settings): ?string {
                $value = trim((string) $settings->get($key));

                return $value === '' ? null : $value;
            });

            foreach ($transport->fields() as $field) {
                if ($field->isSecret() && $this->secretState($field->settingKey) === 'unreadable') {
                    $lines[] = __('mail.status.'.$transport->secretNoun().'_unreadable', ['provider' => $transport->name()]);
                }
            }
        } else {
            $mailer = (string) config('mail.default');
            $nothingChosen = $settings->get(self::ENV_CHOSEN) !== '1';

            $lines[] = match (true) {
                // Nothing saved and the server itself sends nothing: say the plain fact.
                $nothingChosen && MailConfigurator::recordsOnly($mailer) => __('mail.status.not_configured'),
                $mailer === 'log' => __('mail.status.log'),
                $mailer === 'array' => __('mail.status.array'),
                default => __('mail.status.env_mailer', ['mailer' => $mailer]),
            };
        }

        $lines[] = __('mail.status.last_day', app(MailLog::class)->lastDayCounts());
        $lines[] = $settings->get(self::DOMAIN_CONFIRMED) === '1' ? __('mail.status.sender_verified') : __('mail.status.sender_unverified');

        return new HtmlString(implode('<br>', array_map('e', $lines)));
    }

    private function testResultHtml(): HtmlString
    {
        $icon = match ($this->testStatus) {
            'ok' => '✓ ',
            'warn' => '⚠ ',
            default => '✗ ',
        };

        return new HtmlString('<strong>'.$icon.'</strong>'.e((string) $this->testResult));
    }

    private function dnsHtml(): HtmlString
    {
        if ($this->dnsMessage !== null) {
            return new HtmlString(e($this->dnsMessage));
        }

        $html = '';
        $current = null;

        foreach ($this->dnsResults as $row) {
            if ($row['domain'] !== $current) {
                $current = $row['domain'];
                $html .= '<strong>'.e(__('mail.dns.domain_heading', ['domain' => $current])).'</strong><br>';
            }

            $html .= e($this->dnsLine($row['check'], $row['status'])).'<br>';
        }

        return new HtmlString($html);
    }

    private function dnsLine(string $check, string $status): string
    {
        return match ($status) {
            'ok' => '✓ '.__('mail.dns.'.$check.'_ok'),
            'unseen' => '— '.__('mail.dns.'.$check.'_unseen'),
            'skipped' => '— '.__('mail.dns.skipped'),
            default => '— '.__('mail.dns.invalid'),
        };
    }

    private function queueHtml(): HtmlString
    {
        if (! $this->queueLoaded) {
            $this->queueSnapshot = app(QueueHealth::class)->snapshot();
            $this->queueLoaded = true;
        }

        if ($this->queueSnapshot === null) {
            return new HtmlString(e(__('mail.queue.not_available')));
        }

        $lines = [];

        foreach ($this->queueSnapshot as $queue => $row) {
            $name = __('mail.queue.name_'.($queue === 'mail-marketing' ? 'marketing' : 'transactional'));

            $lines[] = $row['pending'] === 0
                ? __('mail.queue.line_empty', ['queue' => $name])
                : __('mail.queue.line', [
                    'queue' => $name,
                    'count' => $row['pending'],
                    'age' => CarbonInterval::seconds((int) $row['oldest_age_seconds'])->cascade()->locale(app()->getLocale())->forHumans(['parts' => 2, 'short' => true]),
                ]);
        }

        $lines[] = __('mail.queue.worker_hint');

        return new HtmlString(implode('<br>', array_map('e', $lines)));
    }
}
