<?php

namespace App\Filament\Pages\Settings;

use App\Couriers\CourierDirectory;
use App\Couriers\CourierSecretUnreadableException;
use App\Couriers\CourierSettings;
use App\Couriers\CourierSyncRun;
use App\Couriers\Settlements\SettlementBuilder;
use App\Couriers\Settlements\SettlementReport;
use App\Couriers\Settlements\SettlementSyncer;
use App\Couriers\SyncCourierPointsJob;
use App\Filament\Concerns\AuthorizesViaStaffPermission;
use App\Filament\NavigationGroup;
use App\Services\ActivityLogger;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Services\PhoneNumbers;
use App\Settings\StoreCountry;
use App\Settings\StoreTimezone;
use BackedEnum;
use DateTimeImmutable;
use EasyCo\Shipping\Carrier\CarrierRegistry;
use EasyCo\Shipping\Carrier\CourierEnvironment;
use EasyCo\Shipping\Carrier\CourierField;
use EasyCo\Shipping\Carrier\CourierOption;
use EasyCo\Shipping\Contracts\CourierDescriptor;
use EasyCo\Shipping\Contracts\CourierHttp;
use EasyCo\Values\EmailAddress;
use EasyCo\Staff\Enums\Permission;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use App\Filament\Design\InfoHint;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;

/**
 * «Куриери» (courier-integration-design.md §5, stage COUR-1a): one section per INSTALLED courier. Permission settings_manage;
 * «Обнови сега» additionally needs shipping_manage. Same shape as MailSettings (SiteSettingsRepository, one Save).
 *
 * NOTHING HERE IS ON A CUSTOMER PATH: the page only writes `couriers.*` settings and starts two staff actions.
 *
 * SECRETS ARE WRITE-ONLY, exactly the MailSettings pattern (mail-design.md §2.1): stored with Crypt::encryptString, never filled
 * into the form, never rendered, dropped from the Livewire state in dehydrate() so a typed one never rides in a snapshot; the
 * form shows «запазена» / «нечетима — въведете отново» from CourierSettings::secretState(); the journal records THAT a key changed,
 * never a value. Test and production credentials are separate keys and separate inputs.
 *
 * «Провери връзката» uses the SAVED settings and shows OK or a CLOSED error code's text. A courier's response body never
 * reaches this class: the descriptor returns a ConnectionCheck, and an unknown code is shown as «неизвестна грешка».
 *
 * LAYOUT (COUR-UI-1): a row of TABS, one per installed courier, and ONE card for the selected one (`?courier=<code>`, a Livewire URL property; an unknown or
 * missing code is the first courier). The form holds ONLY that courier's state (`data.<code>.…`), and «Запази» in the card saves ONLY that courier. Switching
 * with unsaved changes asks first (the tabs view compares `$wire.data` with a baseline taken after every load and save).
 *
 * NOT HERE YET (COUR-3a): the sender profile and the defaults (label format, Q2 switch…). No empty section stands in for them.
 */
class CouriersSettings extends Page
{
    use AuthorizesViaStaffPermission;
    use ServerSideValidation;

    /** @var array<string, mixed> */
    public ?array $data = [];

    /** The courier shown (the query string `?courier=`); always the code of an installed courier once mounted. */
    #[Url(as: 'courier')]
    public string $courier = '';

    /** The last connection check of each courier: closed code only. @var array<string, array{ok: bool, code: ?string}> */
    public array $connection = [];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    /** @var array<string, string> request-lifetime memo of secretState() */
    private array $secretStates = [];

    public function getTitle(): string
    {
        return __('couriers.page.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('couriers.page.navigation_label');
    }

    public static function getNavigationGroup(): NavigationGroup
    {
        return NavigationGroup::ADMIN;
    }

    public static function getNavigationSort(): ?int
    {
        return 34;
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

        $this->courier = $this->resolveCourier($this->courier);
        $this->loadCourier();
    }

    /** The code of an installed courier: the given one, or the first (no code, an unknown code, a code that is not installed). */
    private function resolveCourier(string $code): string
    {
        $codes = array_map(static fn (CourierDescriptor $descriptor): string => $descriptor->code(), app(CourierDirectory::class)->installed());

        return in_array($code, $codes, true) ? $code : ($codes[0] ?? '');
    }

    /** Livewire hook: the tab was clicked (or the URL changed). Loads the other courier's STORED values; what was typed for the first one is discarded. */
    public function updatedCourier(): void
    {
        $this->courier = $this->resolveCourier($this->courier);
        $this->loadCourier();
    }

    /** Fills the form with the SELECTED courier's stored state only (a secret is never filled). */
    private function loadCourier(): void
    {
        $settings = app(SiteSettingsRepository::class);
        $vault = app(CourierSettings::class);
        $directory = app(CourierDirectory::class);
        $descriptor = $directory->descriptor($this->courier);
        $data = [];

        if ($descriptor !== null) {
            $code = $descriptor->code();
            $data[$code] = [
                'enabled' => $vault->isEnabled($code),
                'environment' => $vault->environment($code)->value,
                'map_enabled' => $vault->mapEnabled($code),
            ];

            // COUR-3a.1: the merchant choices (not per environment), as they BEHAVE (a stored one-click without a gateway shows «Ръчно»)
            foreach ($directory->optionsOf($code) as $option) {
                // a choice with one value is shown as text only: no state, nothing is posted
                if (! $this->isSingleValue($option)) {
                    $data[$code]['options'][$option->key] = $this->effectiveOption($directory, $vault, $code, $option);
                }
            }

            foreach (CourierEnvironment::cases() as $environment) {
                foreach ($descriptor->fields() as $field) {
                    // A secret is NEVER filled into the form.
                    $value = $field->isSecret()
                        ? null
                        : ($settings->get($vault->fieldKey($code, $field, $environment)) ?? $field->defaultFor($environment));

                    $data[$code][$field->perEnvironment ? $environment->value : 'common'][$field->name] = $value;
                }
            }
        }

        $this->form->fill($data);
        $this->resetErrorBag();
        $this->secretStates = [];
        // The tabs view takes its "nothing changed yet" picture of the form again.
        $this->dispatch('courier-baseline');
    }

    /** Livewire lifecycle hook: runs before the snapshot is built, so a typed secret never rides in it. */
    public function dehydrate(): void
    {
        if (! is_array($this->data)) {
            return;
        }

        foreach (app(CourierDirectory::class)->installed() as $descriptor) {
            foreach (CourierEnvironment::cases() as $environment) {
                foreach ($descriptor->fields() as $field) {
                    if ($field->isSecret() && isset($this->data[$descriptor->code()][$environment->value]) && is_array($this->data[$descriptor->code()][$environment->value])) {
                        $this->data[$descriptor->code()][$environment->value][$field->name] = null;
                    }
                }
            }
        }
    }

    public function form(Schema $schema): Schema
    {
        $descriptor = app(CourierDirectory::class)->descriptor($this->courier);

        return $schema
            ->components($descriptor === null ? [Text::make(__('couriers.page.no_couriers'))] : [$this->courierCard($descriptor)])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.pages.couriers-tabs')->viewData(fn (): array => $this->tabsData()),
            $this->getFormContentComponent(),
        ]);
    }

    protected function getFormContentComponent(): Component
    {
        // No page-wide save button: every courier's own card has its «Запази».
        return static::withoutNativeValidation(Form::make([EmbeddedSchema::make('form')]))
            ->id('form')
            ->livewireSubmitHandler('save');
    }

    /** @return array<string, mixed> what the tabs view needs: the tabs (code, name, state), the selected code and the intro text */
    private function tabsData(): array
    {
        $registry = app(CarrierRegistry::class);
        $tabs = [];

        foreach (app(CourierDirectory::class)->installed() as $descriptor) {
            $code = $descriptor->code();
            $tabs[] = ['code' => $code, 'name' => $registry->find($code)?->name ?? $code, 'state' => $this->courierState($descriptor)];
        }

        return [
            'tabs' => $tabs,
            'selected' => $this->courier,
            'intro' => InfoHint::make((string) __('couriers.page.intro'), 'couriers_intro'),
            'leaveText' => (string) __('couriers.tabs.confirm_leave'),
        ];
    }

    /** `off` (switched off), `missing` (on, but the credentials of the ACTIVE environment are incomplete), `ready`. From the STORED settings. */
    private function courierState(CourierDescriptor $descriptor): string
    {
        $vault = app(CourierSettings::class);
        $code = $descriptor->code();

        if (! $vault->isEnabled($code)) {
            return 'off';
        }

        return $this->environmentFilled($descriptor, $vault->environment($code)) ? 'ready' : 'missing';
    }

    /** Every REQUIRED field of the environment has a value (a secret: a saved one; an unreadable one counts as missing). Nothing here reads a secret's value. */
    private function environmentFilled(CourierDescriptor $descriptor, CourierEnvironment $environment): bool
    {
        $vault = app(CourierSettings::class);
        $plain = $vault->plainValues($descriptor, $environment);

        foreach ($descriptor->fields() as $field) {
            // the sender and the warehouse (COUR-3a.5) are not access data: they never make the tab say «Липсват данни»
            if (! $field->required || $field->isSender()) {
                continue;
            }

            $filled = $field->isSecret()
                ? $vault->secretState($descriptor->code(), $field, $environment) === 'saved'
                : isset($plain[$field->name]) && $plain[$field->name] !== '';

            if (! $filled) {
                return false;
            }
        }

        return true;
    }

    private function badge(string $text, string $color): string
    {
        return Blade::render('<x-filament::badge :color="$color" size="sm">{{ $text }}</x-filament::badge>', ['text' => $text, 'color' => $color]);
    }

    private function courierCard(CourierDescriptor $descriptor): Section
    {
        $code = $descriptor->code();
        $name = app(CarrierRegistry::class)->find($code)?->name ?? $code;
        $directory = app(CourierDirectory::class);
        $columns = ['default' => 1, '@md' => 2];

        // The general fields of the courier (open): the switch, the environment, the map.
        $general = Section::make(__('couriers.sections.general'))
            ->compact()
            ->collapsible()
            ->gridContainer()
            ->columns($columns)
            ->schema([
                Toggle::make("{$code}.enabled")
                    ->label(__('couriers.common.enabled'))
                    ->afterLabel(InfoHint::make((string) __('couriers.common.enabled_help'), "{$code}_enabled")),
                Select::make("{$code}.environment")
                    ->label(__('couriers.common.environment'))
                    ->afterLabel(InfoHint::make((string) __('couriers.common.environment_help'), "{$code}_environment"))
                    ->options([
                        CourierEnvironment::TEST->value => __('couriers.common.env_test'),
                        CourierEnvironment::PRODUCTION->value => __('couriers.common.env_production'),
                    ])
                    ->native(false)
                    ->selectablePlaceholder(false),
                Toggle::make("{$code}.map_enabled")
                    ->label(__('couriers.common.map_enabled'))
                    ->afterLabel(InfoHint::make((string) __('couriers.common.map_enabled_help'), "{$code}_map_enabled")),
            ]);

        $components = [$general];

        // COUR-3a.1: «Товарителници» and the cash-on-delivery receipt, declared by the courier's own package (none when it declares none)
        $options = array_map(fn (CourierOption $option): Component => $this->optionComponent($directory, $code, $option), $directory->optionsOf($code));

        if ($options !== []) {
            $components[] = Section::make(__('couriers.options.section'))->compact()->collapsible()->gridContainer()->columns($columns)->schema($options);
        }

        // COUR-3a.5: «Подател и склад» (only for a courier that declares sender fields), saved by the card's own «Запази»
        $senderFields = array_values(array_filter($descriptor->fields(), static fn (CourierField $field): bool => $field->isSender()));

        if ($senderFields !== []) {
            $components[] = Section::make(__('couriers.sender.section'))
                ->extraAttributes(['data-courier-sender' => $code])
                ->compact()
                ->collapsible()
                ->gridContainer()
                ->columns($columns)
                ->schema($this->senderComponents($code, $senderFields));
        }

        // «Производствена среда» first (the usual one), then «Тестова среда»: both closed; the badges say which is active and whether it is filled.
        foreach ([CourierEnvironment::PRODUCTION, CourierEnvironment::TEST] as $environment) {
            $components[] = Section::make(fn (): HtmlString => $this->environmentHeading($descriptor, $environment))
                ->compact()
                ->collapsible()
                ->collapsed()
                ->gridContainer()
                ->columns($columns)
                ->schema(array_map(
                    fn (CourierField $field): Component => $this->fieldComponent($code, $environment, $field),
                    array_values(array_filter($descriptor->fields(), static fn (CourierField $field): bool => ! $field->isSender())),
                ));
        }

        $components[] = Flex::make([
            Actions::make([
                Action::make("test_{$code}")
                    ->label(__('couriers.test.button'))
                    ->size('sm')
                    ->color('gray')
                    ->action(fn () => $this->checkConnection($code)),
            ])->key("test-actions-{$code}")->grow(false),
            Text::make(InfoHint::make((string) __('couriers.test.help'), "{$code}_test"))->grow(false),
        ])->verticalAlignment('center');
        $components[] = Text::make(fn (): HtmlString => $this->connectionHtml($code))
            ->visible(fn (): bool => isset($this->connection[$code]));

        $components[] = Text::make(fn (): HtmlString => $this->lastRunHtml($code, $name));
        $components[] = Text::make(fn (): HtmlString => $this->reportHtml($code));
        $components[] = Actions::make([
            Action::make("sync_{$code}")
                ->label(__('couriers.sync.button'))
                ->size('sm')
                ->color('gray')
                ->visible(fn (): bool => static::staffCanForAction(Permission::SHIPPING_MANAGE))
                ->action(fn () => $this->syncNow($code)),
        ])->key("sync-actions-{$code}");

        return Section::make(fn (): HtmlString => $this->cardHeading($descriptor, $name))
            ->extraAttributes(['data-courier-card' => $code])
            ->headerActions([
                Action::make('save')
                    ->label(__('couriers.page.save_label'))
                    ->size('sm')
                    ->submit('save'),
            ])
            ->schema($components);
    }

    /** The card's heading: the courier's name (the biggest text of the card) and its state badge. */
    private function cardHeading(CourierDescriptor $descriptor, string $name): HtmlString
    {
        $state = $this->courierState($descriptor);
        $badge = $this->badge(__('couriers.state.'.$state), ['off' => 'gray', 'ready' => 'success', 'missing' => 'warning'][$state]);

        return new HtmlString('<span class="cr-name">'.e($name).'</span> <span class="cr-state" data-courier-state="'.e($state).'">'.$badge.'</span>');
    }

    /** An environment section's heading: its name, «Активна» when it is the one in use, and «Попълнено» / «Липсват данни». Never a value. */
    private function environmentHeading(CourierDescriptor $descriptor, CourierEnvironment $environment): HtmlString
    {
        $active = app(CourierSettings::class)->environment($descriptor->code()) === $environment;
        $filled = $this->environmentFilled($descriptor, $environment);
        $html = '<span data-courier-env="'.e($environment->value).'">'.e((string) __('couriers.common.section_'.$environment->value)).'</span>';

        if ($active) {
            $html .= ' <span data-courier-env-active="'.e($environment->value).'">'.$this->badge(__('couriers.env.active'), 'primary').'</span>';
        }

        return new HtmlString($html.' <span data-courier-env-filled="'.($filled ? '1' : '0').'">'.$this->badge(__($filled ? 'couriers.env.filled' : 'couriers.env.missing'), $filled ? 'success' : 'warning').'</span>');
    }

    /** The value a choice BEHAVES with: «Товарителници» is `manual` unless a stored one-click has a gateway behind it; any other is the stored or default value. */
    private function effectiveOption(CourierDirectory $directory, CourierSettings $vault, string $code, CourierOption $option): string
    {
        return $option->key === CourierOption::WAYBILLS ? $directory->waybillMode($code) : $vault->option($code, $option);
    }

    /** A choice with ONE value is not a choice: it is shown as text, not as a field, and is neither posted nor saved. */
    private function isSingleValue(CourierOption $option): bool
    {
        return count($option->values) === 1;
    }

    private function optionComponent(CourierDirectory $directory, string $code, CourierOption $option): Component
    {
        $values = $option->values;
        $hint = __('couriers.options.'.$option->key.'_help');

        if ($this->isSingleValue($option)) {
            return Text::make(new HtmlString(
                '<div data-courier-option="'.e($code.'.'.$option->key).'" class="cr-option fi-fo-field">'
                .'<div class="cr-option-label">'.e((string) __('couriers.options.'.$option->key)).InfoHint::make((string) $hint, $code.'_'.$option->key).'</div>'
                .'<div class="cr-option-value">'.e((string) __('couriers.options.values.'.$option->values[0])).'</div>'
                .'</div>'
            ));
        }

        // COUR-3a.3.1: a short free text checked by the option's own pattern (BOX NOW's order-number prefix)
        if ($option->isText()) {
            return TextInput::make("{$code}.options.{$option->key}")
                ->label(__('couriers.options.'.$option->key))
                ->afterLabel(InfoHint::make((string) $hint, $code.'_'.$option->key))
                ->regex((string) $option->pattern)
                ->extraInputAttributes(['data-courier-option' => $code.'.'.$option->key]);
        }

        // One click is offered only where the courier can create the waybill itself (a shipment gateway); none can yet.
        if ($option->key === CourierOption::WAYBILLS && ! $directory->hasGateway($code)) {
            $values = array_values(array_diff($values, [CourierOption::WAYBILLS_ONE_CLICK]));
            $hint = __('couriers.options.waybills_no_gateway');
        }

        // MOD-4 (X6): where one-click is only in a module, one plain line under the choice (null = nothing: a gateway exists, or the hints are off).
        $moduleHint = $option->key === CourierOption::WAYBILLS ? app(\App\Modules\ModuleHintLines::class)->oneClickWaybill($code) : null;

        return Select::make("{$code}.options.{$option->key}")
            ->label(__('couriers.options.'.$option->key))
            ->afterLabel(InfoHint::make((string) $hint, $code.'_'.$option->key))
            ->helperText($moduleHint)
            ->options(array_combine($values, array_map(static fn (string $value): string => (string) __('couriers.options.values.'.$value), $values)))
            ->native(false)
            ->selectablePlaceholder(false);
    }

    /**
     * The inputs of «Подател и склад»: a per-environment field (the warehouse number differs between the stage and the production site) once per environment, the
     * others once. Two per row on a wide card. Nothing is pre-filled and nothing is secret.
     *
     * @param  list<CourierField>  $fields
     * @return list<Component>
     */
    private function senderComponents(string $code, array $fields): array
    {
        $components = [];

        foreach ($fields as $field) {
            if ($field->perEnvironment) {
                foreach ([CourierEnvironment::PRODUCTION, CourierEnvironment::TEST] as $environment) {
                    $components[] = $this->fieldComponent($code, $environment, $field);
                }

                continue;
            }

            $components[] = $this->fieldComponent($code, null, $field);
        }

        return $components;
    }

    /** `data.<code>.<environment>.<name>` for a per-environment field, `data.<code>.common.<name>` for one that is not. */
    private function fieldPath(string $code, ?CourierEnvironment $environment, CourierField $field): string
    {
        return $field->perEnvironment && $environment !== null ? "{$code}.{$environment->value}.{$field->name}" : "{$code}.common.{$field->name}";
    }

    private function fieldComponent(string $code, ?CourierEnvironment $environment, CourierField $field): Component
    {
        $path = $this->fieldPath($code, $environment, $field);
        $label = __('couriers.'.$field->label);

        if ($field->isSender() && $field->perEnvironment && $environment !== null) {
            $label .= ' — '.mb_strtolower((string) __('couriers.common.env_'.$environment->value));
        }

        $hintKey = "{$code}_".($field->isSender() ? 'sender_' : '').($environment?->value ?? 'all')."_{$field->name}";

        if ($field->isSecret()) {
            return TextInput::make($path)
                ->label($label)
                ->password()
                ->autocomplete('new-password')
                ->placeholder(fn (): ?string => $this->secretState($code, $field, $environment) === 'saved' ? __('couriers.secret.saved_placeholder') : null)
                ->afterLabel(fn (): HtmlString => InfoHint::make((string) __('couriers.secret.help_'.$this->secretState($code, $field, $environment)), $hintKey))
                // The ONE explanation that stays visible: a stored secret that cannot be read must be typed again (a warning, not a hint).
                ->helperText(fn (): ?string => $this->secretState($code, $field, $environment) === 'unreadable' ? __('couriers.secret.help_unreadable') : null)
                ->maxLength($field->max)
                ->rules(['nullable', 'not_regex:/[\x00-\x1F\x7F]/'])
                ->validationMessages(['not_regex' => __('couriers.validation.secret_plain')]);
        }

        $input = TextInput::make($path)->label($label)->maxLength($field->max);

        if ($field->kind === CourierField::HOST) {
            $input->afterLabel(InfoHint::make((string) __('couriers.'.$field->label.'_help'), $hintKey))
                ->rules([
                    static fn (): \Closure => static function (string $attribute, mixed $value, \Closure $fail) use ($field): void {
                        if (is_string($value) && trim($value) !== '' && $field->cleanHost($value) === null) {
                            $fail(__('couriers.validation.api_host'));
                        }
                    },
                ]);
        }

        // COUR-3a.5: the sender's fields. The hint is the field's own `_help` text; what was typed is trimmed before it is checked.
        if ($field->isSender()) {
            $input->trim()->afterLabel(InfoHint::make((string) __('couriers.'.$field->label.'_help'), $hintKey));
        }

        if ($field->pattern !== null) {
            $input->regex($field->pattern)->validationMessages(['regex' => __('couriers.validation.'.$field->name)]);
        }

        if ($field->kind === CourierField::EMAIL) {
            $input->type('email')->rules([
                static fn (): \Closure => static function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && trim($value) !== '' && EmailAddress::tryFrom($value) === null) {
                        $fail(__('couriers.validation.sender_email'));
                    }
                },
            ]);
        }

        if ($field->kind === CourierField::PHONE) {
            $input->rules([
                static fn (): \Closure => static function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && trim($value) !== '' && self::phoneE164($value) === null) {
                        $fail(__('couriers.validation.sender_phone'));
                    }
                },
            ]);
        }

        return $input;
    }

    /** The sender's phone as E.164 (a valid number of the store's country, or written with + / 00), or null. */
    private static function phoneE164(string $value): ?string
    {
        return PhoneNumbers::parse($value, app(StoreCountry::class)->currentOrNull())?->e164();
    }

    public function save(): void
    {
        $this->guard();

        $data = $this->form->getState();
        $settings = app(SiteSettingsRepository::class);
        $vault = app(CourierSettings::class);
        $journal = app(ActivityLogger::class);
        $directory = app(CourierDirectory::class);
        $firstSyncs = [];

        // ONLY the shown courier: its keys, its journal lines, its validation (the form holds nobody else's state).
        foreach (array_filter([$directory->descriptor($this->courier)]) as $descriptor) {
            $code = $descriptor->code();
            $input = is_array($data[$code] ?? null) ? $data[$code] : [];
            $changed = [];

            $write = function (string $key, ?string $value, bool $showValue = false) use ($settings, $code, $journal): void {
                $old = $settings->get($key);
                $value = $value === null || $value === '' ? null : $value;

                if ($old === $value) {
                    return;
                }

                $value === null ? $settings->forget($key) : $settings->set($key, $value);
                // The fact that it changed; a value only for the three switches (never a credential).
                $journal->logFieldChanged('courier_settings', $code, $key, $showValue ? $old : null, $showValue ? ($value ?? 'off') : 'changed');
            };

            $wasEnabled = $vault->isEnabled($code);
            $enabled = ! empty($input['enabled']);

            $write($vault->key($code, CourierSettings::ENABLED), $enabled ? '1' : null, true);

            if ($enabled && ! $wasEnabled) {
                // The clock for «never synced yet» (CourierSyncStaleSource).
                $settings->set($vault->key($code, CourierSettings::ENABLED_AT), (new DateTimeImmutable)->format('Y-m-d H:i:s'));
                // First time on: its settlements and points are fetched at once (courier-integration-design.md §3.4), not tonight.
                if (! app(SettlementSyncer::class)->hasRun($code)) {
                    $firstSyncs[] = $code;
                }
            }

            $environment = CourierEnvironment::fromStored(is_scalar($input['environment'] ?? null) ? (string) $input['environment'] : null);
            $write($vault->key($code, CourierSettings::ENVIRONMENT), $environment->value, true);
            // stored as '1' / '0': ON is the default, so «off» must be a stored value, never an absent one
            $write($vault->key($code, CourierSettings::MAP_ENABLED), ! empty($input['map_enabled']) ? '1' : '0', true);

            // COUR-3a.1: a changed choice is written (plain text, journalled with its value: never a secret); the default is stored as ABSENT;
            // a value equal to what the choice already BEHAVES with is not rewritten (a stored one-click without a gateway stays as stored).
            foreach ($directory->optionsOf($code) as $option) {
                if ($this->isSingleValue($option)) {
                    continue;
                }

                $posted = $input['options'][$option->key] ?? null;

                // an emptied text field is posted as null: that is the empty text, which clears the stored value
                if ($option->isText() && $posted === null) {
                    $posted = '';
                }

                if (is_string($posted) && $option->isText()) {
                    $posted = trim($posted);
                }

                if (! is_string($posted) || ! $option->accepts($posted)) {
                    continue;
                }

                if ($posted === $this->effectiveOption($directory, $vault, $code, $option)) {
                    continue;
                }

                $write($vault->key($code, $option->key), $posted === $option->default ? null : $posted, true);
            }

            foreach (CourierEnvironment::cases() as $env) {
                foreach ($descriptor->fields() as $field) {
                    // a field that is not per environment is saved once, from its own place
                    if (! $field->perEnvironment && $env !== CourierEnvironment::TEST) {
                        continue;
                    }

                    $value = $input[$field->perEnvironment ? $env->value : 'common'][$field->name] ?? null;
                    $value = is_scalar($value) ? trim((string) $value) : '';
                    $key = $vault->fieldKey($code, $field, $env);

                    if ($field->isSecret()) {
                        // Write-only: empty keeps the stored value; a typed one replaces it, encrypted. The raw value goes nowhere else.
                        if ($value !== '') {
                            $settings->set($key, Crypt::encryptString($value));
                            $journal->logFieldChanged('courier_settings', $code, $key, null, 'changed');
                        }

                        continue;
                    }

                    if ($field->kind === CourierField::HOST && $value !== '') {
                        $value = (string) $field->cleanHost($value);
                    }

                    if ($field->kind === CourierField::PHONE && $value !== '') {
                        $value = (string) self::phoneE164($value);
                    }

                    if ($value !== '' && ! $field->accepts($value)) {
                        $value = '';
                    }

                    $write($key, $value);
                }
            }
        }

        foreach ($firstSyncs as $code) {
            SyncCourierPointsJob::dispatch($code, 'manual', true);
        }

        $this->dehydrate();
        $this->secretStates = [];
        // What is on the screen is now what is stored: the unsaved-changes check starts again from here.
        $this->dispatch('courier-baseline');

        Notification::make()->title(__('couriers.page.saved_notification'))->success()->send();
    }

    /** «Провери връзката»: the SAVED settings of the courier's current environment; the result is a closed code. */
    public function checkConnection(string $code): void
    {
        $this->guard();

        $descriptor = app(CourierDirectory::class)->descriptor($code);
        abort_if($descriptor === null, 404);

        $key = 'courier-check:'.(string) Filament::auth()->id();

        if (RateLimiter::tooManyAttempts($key, 10)) {
            $this->connection[$code] = ['ok' => false, 'code' => 'too_many_checks'];

            return;
        }

        RateLimiter::hit($key, 60);

        if (! app(CourierDirectory::class)->isEnabled($code)) {
            $this->connection[$code] = ['ok' => false, 'code' => 'not_enabled'];

            return;
        }

        try {
            $credentials = app(CourierSettings::class)->credentials($descriptor);
        } catch (CourierSecretUnreadableException) {
            $this->connection[$code] = ['ok' => false, 'code' => 'credentials_unreadable'];

            return;
        }

        $result = $descriptor->checkConnection(app(CourierHttp::class), $credentials);

        $this->connection[$code] = ['ok' => $result->ok, 'code' => $result->code];
    }

    /** «Обнови сега»: the same job as the night run, for one courier; at most once per 5 minutes per courier. */
    public function syncNow(string $code): void
    {
        $this->guard();
        abort_unless(static::staffCanForAction(Permission::SHIPPING_MANAGE), 403);

        $directory = app(CourierDirectory::class);

        if (! $directory->isEnabled($code)) {
            Notification::make()->title(__('couriers.sync.not_enabled'))->warning()->send();

            return;
        }

        // Atomic: only the first of two clicks inside five minutes gets through.
        if (! Cache::add('couriers:sync-now:'.$code, 1, 300)) {
            Notification::make()->title(__('couriers.sync.throttled'))->warning()->send();

            return;
        }

        SyncCourierPointsJob::dispatch($code, 'manual');

        Notification::make()
            ->title(__('couriers.sync.queued', ['courier' => app(CarrierRegistry::class)->find($code)?->name ?? $code]))
            ->success()
            ->send();
    }

    /** none | saved | unreadable; the secret itself never reaches this class. */
    private function secretState(string $code, CourierField $field, CourierEnvironment $environment): string
    {
        return $this->secretStates["{$code}.{$environment->value}.{$field->name}"] ??= app(CourierSettings::class)->secretState($code, $field, $environment);
    }

    private function connectionHtml(string $code): HtmlString
    {
        $result = $this->connection[$code] ?? null;

        if ($result === null) {
            return new HtmlString('');
        }

        if ($result['ok']) {
            return new HtmlString('<strong>✓ </strong>'.e(__('couriers.test.ok')));
        }

        $closed = (string) $result['code'];

        return new HtmlString('<strong>✗ </strong>'.e(__('couriers.test.failed', ['message' => $this->errorText($closed, $code), 'code' => $closed])));
    }

    /** The text of a CLOSED code; anything else is «неизвестна грешка», so nothing a courier said can reach the page. */
    private function errorText(string $code, ?string $courier = null): string
    {
        // `courier_error:7`: the closed code plus the INTEGER a courier sent (never its text): «Грешка от Спиди (код 7)».
        if (preg_match('/^courier_error:(\d{1,6})$/D', $code, $m) === 1) {
            return __('couriers.errors.courier_error_code', ['courier' => CourierDirectory::label($courier ?? ''), 'code' => $m[1]]);
        }

        $key = 'couriers.errors.'.$code;
        $text = __($key);

        return $text === $key ? __('couriers.errors.unknown_error') : $text;
    }

    /** The short settlement report: counts and a handful of names, derived on every render. */
    private function reportHtml(string $code): HtmlString
    {
        $report = app(SettlementReport::class)->for($code);
        $built = app(SiteSettingsRepository::class)->get(app(CourierSettings::class)->key($code, SettlementSyncer::SYNCED_AT));
        $lines = ['<strong>'.e(__('couriers.report.heading')).'</strong>'];

        if (! isset(SettlementBuilder::COLUMNS[$code])) {
            $lines[] = e(__('couriers.report.no_settlements'));
        }

        $lines[] = e(__('couriers.report.line', ['mapped' => $report['mapped'], 'unmatched' => $report['unmatched'], 'splits' => $report['splits'], 'total' => $report['points_total'], 'unmapped' => $report['points_unmapped']]));

        if ($report['unmatched_names'] !== []) {
            $lines[] = e(__('couriers.report.unmatched_names', ['names' => implode(', ', $report['unmatched_names'])]));
        }

        if ($report['split_names'] !== []) {
            $lines[] = e(__('couriers.report.split_names', ['names' => implode(', ', $report['split_names'])]));
        }

        $lines[] = e($built === null
            ? __('couriers.report.never_built')
            : __('couriers.report.built_at', ['when' => (new DateTimeImmutable($built, new \DateTimeZone('UTC')))->setTimezone(app(StoreTimezone::class)->zone())->format('Y-m-d H:i')]));

        return new HtmlString(implode('<br>', $lines));
    }

    private function lastRunHtml(string $code, string $name): HtmlString
    {
        $run = CourierSyncRun::query()->where('carrier_code', $code)->orderByDesc('started_at')->orderByDesc('id')->first();
        $heading = '<strong>'.e(__('couriers.sync.heading')).'</strong><br>';

        if ($run === null) {
            return new HtmlString($heading.e(__('couriers.sync.never')));
        }

        $when = $run->started_at->setTimezone(app(StoreTimezone::class)->zone())->format('Y-m-d H:i');
        $text = __('couriers.sync.last', [
            'when' => $when,
            'outcome' => __('couriers.sync.outcome.'.$run->outcome),
            'seen' => $run->seen,
            'new' => $run->new_count,
            'changed' => $run->changed,
            'deactivated' => $run->deactivated,
            'skipped' => $run->skipped,
        ]);

        $html = $heading.e($text);

        if ($run->error_code !== null) {
            $html .= '<br>'.e(__('couriers.sync.last_error', ['message' => $this->errorText((string) $run->error_code, $code), 'code' => (string) $run->error_code]));
        }

        return new HtmlString($html);
    }
}
