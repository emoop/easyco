<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\AuthorizesViaStaffPermission;
use App\Filament\NavigationGroup;
use App\Models\ActivityLogModel;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Support\StoreDateTime;
use BackedEnum;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Persistence\Eloquent\RoleModel;
use EasyCo\Staff\Persistence\Eloquent\StaffModel;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The GLOBAL activity log view — every entity_type, not scoped to one
 * Product the way ProductResource\Pages\ProductActivityLog is (that
 * page's own per-record History action stays; this is the separate,
 * "browse everything" surface). Mirrors that page's Page+HasTable+
 * InteractsWithTable shape.
 *
 * NAV-VISIBLE ONLY WHEN THE SETTING IS ON (shouldRegisterNavigation())
 * — and mount() independently enforces the SAME combined "setting on
 * AND SETTINGS_MANAGE" condition (isAccessible() below), so a direct
 * URL hit still 403s under either failing condition, Administrator
 * included, even with the nav link hidden — the established
 * "canAccess() re-checked at mount(), never trusted from the nav
 * render alone" pattern every other gated page in this project already
 * follows (see LocaleSettings::canAccess()'s own docblock for why the
 * permission half of this lives here, not on the shared trait).
 */
class ActivityLogJournal extends Page implements HasTable
{
    use AuthorizesViaStaffPermission;
    use InteractsWithTable;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-clipboard-document-list';

    public function getTitle(): string
    {
        return __('journal.title');
    }

    /** Right after Settings (sort 30) — see LocaleSettings::getNavigationSort()'s own docblock for the group/sort reasoning. */
    public static function getNavigationGroup(): NavigationGroup
    {
        return NavigationGroup::ADMIN;
    }

    public static function getNavigationSort(): ?int
    {
        return 40;
    }

    public static function getNavigationLabel(): string
    {
        return __('journal.navigation_label');
    }

    protected static function accessPermission(): ?Permission
    {
        return Permission::SETTINGS_MANAGE;
    }

    /** See LocaleSettings::canAccess()'s own docblock for why this is defined locally, not on the shared trait. */
    public static function canAccess(): bool
    {
        return static::staffCanForAction(static::accessPermission());
    }

    /**
     * BOTH conditions, independently of each other: the setting off
     * hides the link even for an Administrator (nothing to browse, by
     * the merchant's own choice), and lacking SETTINGS_MANAGE hides it
     * even when the setting is on (a Manager/Product Entry never sees
     * this regardless — SETTINGS_MANAGE is Administrator-only,
     * confirmed against StaffSystemRolesSeeder). shouldRegisterNavigation()
     * itself is the real, current Filament\Pages\Page method (confirmed
     * against the installed v5.8.1 source) — this is purely a nav-link
     * visibility gate; canAccess()/mount() below enforce the real
     * authorization boundary independently, so a direct URL hit still
     * 403s under either condition.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return static::isAccessible();
    }

    /**
     * Shared by shouldRegisterNavigation() and mount() — a REAL,
     * confirmed gap found while testing: mount() checking canAccess()
     * ALONE let an Administrator reach this page via a direct URL hit
     * even with the setting off (SETTINGS_MANAGE alone was satisfied;
     * nothing else stopped it). While the setting is off, this page
     * has nothing to show by the merchant's own choice — direct-URL
     * access must 403 for EVERY role then, Administrator included, not
     * just the nav link staying hidden.
     */
    private static function isAccessible(): bool
    {
        return app(SiteSettingsRepository::class)->get('admin.activity_log_enabled') === '1'
            && static::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::isAccessible(), 403);
    }

    /**
     * SEC-5e (F13): mount() runs once, when the page is opened; a sort, a search or a page of the table is a later Livewire request that
     * does not run it. The setting and the permission are asked again on EVERY request: the journal switched off, or SETTINGS_MANAGE taken
     * away, stops the very next one.
     */
    public function hydrate(): void
    {
        abort_unless(static::isAccessible(), 403);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(ActivityLogModel::query())
            // Same real tie-breaker reasoning as ProductActivityLog's
            // own identical defaultSort() — see that page's docblock.
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('occurred_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('occurred_at')
                    ->label(__('journal.columns.occurred_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('entity_type')
                    ->label(__('journal.columns.entity_type'))
                    ->formatStateUsing(fn (string $state): string => static::entityLabel($state)),
                TextColumn::make('entity_id')
                    ->label(__('journal.columns.entity_id'))
                    ->formatStateUsing(fn (ActivityLogModel $record): string => static::entityReference($record))
                    ->searchable(),
                TextColumn::make('action')
                    ->label(__('journal.columns.action'))
                    ->formatStateUsing(fn (ActivityLogModel $record): string => static::actionLabel($record)),
                TextColumn::make('old_value')
                    ->label(__('journal.columns.old_value'))
                    ->formatStateUsing(fn (?string $state): ?string => static::valueLabel($state)),
                TextColumn::make('new_value')
                    ->label(__('journal.columns.new_value'))
                    ->formatStateUsing(fn (?string $state): ?string => static::valueLabel($state)),
                TextColumn::make('staff_name')
                    ->label(__('journal.columns.staff_name'))
                    ->formatStateUsing(fn (?string $state): string => $state ?? __('journal.system_actor')),
            ])
            ->filters([
                SelectFilter::make('entity_type')
                    ->label(__('journal.columns.entity_type'))
                    ->options(fn (): array => ActivityLogModel::query()
                        ->distinct()
                        ->orderBy('entity_type')
                        ->pluck('entity_type', 'entity_type')
                        ->map(fn (string $type): string => static::entityLabel($type))
                        ->all()),
                SelectFilter::make('staff_name')
                    ->label(__('journal.columns.staff_name'))
                    ->options(fn (): array => ActivityLogModel::query()
                        ->whereNotNull('staff_name')
                        ->distinct()
                        ->orderBy('staff_name')
                        ->pluck('staff_name', 'staff_name')
                        ->all()),
                Filter::make('occurred_at')
                    ->label(__('journal.filters.date_range'))
                    ->schema([
                        DatePicker::make('from')
                            ->label(__('journal.filters.date_from')),
                        DatePicker::make('until')
                            ->label(__('journal.filters.date_until')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        [$start, $end] = static::utcRange($data['from'] ?? null, $data['until'] ?? null);

                        return $query
                            ->when($start, fn (Builder $query, string $start): Builder => $query->where('occurred_at', '>=', $start))
                            ->when($end, fn (Builder $query, string $end): Builder => $query->where('occurred_at', '<', $end));
                    }),
            ]);
    }

    /**
     * FIX-1: the day the merchant picks is a STORE day, and `occurred_at` is stored in UTC. «From 15.01 until 15.01» is therefore the UTC range
     * [15.01 00:00 store time, 16.01 00:00 store time) — the day's own length in the store's zone (23 / 24 / 25 hours around a clock change),
     * compared as a range, never with `whereDate()` on the UTC date. A blank or unreadable day leaves its side open.
     *
     * @return array{0: ?string, 1: ?string} the UTC start (inclusive) and end (exclusive) as 'Y-m-d H:i:s', each null when open
     */
    public static function utcRange(mixed $from, mixed $until): array
    {
        $edge = static function (mixed $day, int $plusDays): ?string {
            if (! is_string($day) || preg_match('/^\d{4}-\d{2}-\d{2}/', $day) !== 1) {
                return null;
            }

            // The calendar day, then the next one by plain date arithmetic; StoreDateTime reads «00:00» in the store's zone (summer time included).
            $date = (new \DateTimeImmutable(substr($day, 0, 10), new \DateTimeZone('UTC')))->modify(($plusDays >= 0 ? '+' : '').$plusDays.' day')->format('Y-m-d');

            return StoreDateTime::tryParse($date.' 00:00:00')?->format('Y-m-d H:i:s');
        };

        return [$edge($from, 0), $edge($until, 1)];
    }

    /**
     * The readable name of an entity type where the journal knows one (`journal.entities.<type>`: «Промокод» / «Promo code»); any other type is shown as it is stored.
     */
    protected static function entityLabel(string $type): string
    {
        $key = 'journal.entities.'.$type;
        $label = __($key);

        return $label === $key ? $type : $label;
    }

    /**
     * A comparably simple version of ProductActivityLog::actionLabel()
     * — not reused as-is, since that one resolves field labels against
     * products.fields.* / AttributeDefinitionModel specifically, which
     * makes no sense for a non-product entity_type. Here, 'updated'
     * shows the raw field name — this global view has no single
     * per-entity-type translation table to consult.
     */
    protected static function actionLabel(ActivityLogModel $record): string
    {
        if ($record->action === 'created') {
            return __('journal.action_created');
        }

        // STAFF-2: a readable name for the fields of the staff and role entries (`journal.fields.<type>.<field>`); any other field is shown as stored
        $key = 'journal.fields.'.$record->entity_type.'.'.$record->field;
        $label = __($key);

        return $label === $key ? (string) $record->field : $label;
    }

    /**
     * STAFF-2: a staff member or a role is shown by its name, not by its id (the id when the row is gone); every other entity shows the id as stored.
     */
    protected static function entityReference(ActivityLogModel $record): string
    {
        if ($record->entity_type === 'staff') {
            $staff = StaffModel::query()->find($record->entity_id);

            return $staff !== null ? $staff->name.' ('.$staff->email.')' : (string) $record->entity_id;
        }

        if ($record->entity_type === 'role') {
            return RoleModel::query()->find($record->entity_id)?->name ?? (string) $record->entity_id;
        }

        return (string) $record->entity_id;
    }

    /** STAFF-2: the few fixed values of the staff entries (`journal.values.<value>`: «зададена от друг служител»); any other value is shown as stored. */
    protected static function valueLabel(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $key = 'journal.values.'.$value;
        $label = __($key);

        return $label === $key ? $value : $label;
    }
}
