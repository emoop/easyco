<?php

namespace App\Console\Commands;

use EasyCo\Address\Enums\AddressDeliveryType;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `php artisan addresses:clean-book [--apply]` (CHK-PP-3). A DRY RUN unless --apply is given. Accounts only (account_id not null); guest rows are
 * never touched.
 *
 * 1. Stored offices and lockers are DELETED. The only reference to addresses.id is orders.address_id (nullOnDelete, traceability only): every page
 *    and mail shows the order's own destination columns, so an order loses nothing but the link. Detaching instead would keep a name and a phone in
 *    a row that no account owns, out of reach of the privacy erasure and export.
 * 2. An account with street addresses and no default street address gets the most recently updated one (the higher id on a tie).
 *
 * The output holds ids and counts only. `updated_at` is not moved. A second --apply changes nothing.
 */
class CleanAddressBook extends Command
{
    protected $signature = 'addresses:clean-book {--apply : Change the data (without it nothing is written)}';

    protected $description = 'Remove stored offices and lockers from account address books and set a missing default. A dry run unless --apply.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $accountIds = DB::table('addresses')->whereNotNull('account_id')->distinct()->orderBy('account_id')->pluck('account_id');

        $this->line($apply ? 'APPLY: the address books are being changed.' : 'DRY RUN: nothing is changed (pass --apply to change the data).');

        $accounts = $deleted = $referenced = $defaults = 0;

        foreach ($accountIds as $accountId) {
            $plan = $apply
                ? DB::transaction(fn (): array => $this->apply((int) $accountId, $this->plan((int) $accountId, lock: true)))
                : $this->plan((int) $accountId, lock: false);

            if ($plan['delete'] === [] && $plan['default'] === null) {
                continue;
            }

            $accounts++;
            $deleted += count($plan['delete']);
            $referenced += count($plan['referenced']);
            $defaults += $plan['default'] === null ? 0 : 1;

            $this->line(sprintf(
                '  account %d: delete address ids [%s]%s; new default: %s',
                $accountId,
                implode(', ', $plan['delete']),
                $plan['referenced'] === [] ? '' : sprintf(' (referenced by orders: %s)', implode(', ', $plan['referenced'])),
                $plan['default'] === null ? 'none needed' : 'address '.$plan['default'],
            ));
        }

        $this->line(sprintf(
            '%s: %d account(s), %d pick-up row(s) (%d referenced by orders), %d default(s).',
            $apply ? 'Changed' : 'Would change',
            $accounts,
            $deleted,
            $referenced,
            $defaults,
        ));

        return self::SUCCESS;
    }

    /** @return array{delete: list<int>, referenced: list<int>, default: ?int} */
    private function plan(int $accountId, bool $lock): array
    {
        $query = DB::table('addresses')->where('account_id', $accountId)->orderBy('id');
        $rows = ($lock ? $query->lockForUpdate() : $query)->get(['id', 'delivery_type', 'default_marker', 'updated_at']);

        [$streets, $points] = $rows->partition(fn (object $row): bool => $row->delivery_type === AddressDeliveryType::STREET_ADDRESS->value);
        $delete = $points->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();

        $default = null;

        if ($streets->isNotEmpty() && $streets->whereNotNull('default_marker')->isEmpty()) {
            $default = (int) $streets->sortBy([['updated_at', 'desc'], ['id', 'desc']])->first()->id;
        }

        $referenced = $delete === [] ? [] : DB::table('orders')->whereIn('address_id', $delete)->distinct()->orderBy('address_id')->pluck('address_id')->map(fn ($id): int => (int) $id)->all();

        return ['delete' => $delete, 'referenced' => $referenced, 'default' => $default];
    }

    /**
     * The deletion comes first, so a default held by a pick-up row is free before the new one is set (UNIQUE(account_id, default_marker)).
     *
     * @param  array{delete: list<int>, referenced: list<int>, default: ?int}  $plan
     * @return array{delete: list<int>, referenced: list<int>, default: ?int}
     */
    private function apply(int $accountId, array $plan): array
    {
        if ($plan['delete'] !== []) {
            DB::table('addresses')->where('account_id', $accountId)->whereIn('id', $plan['delete'])->delete();
        }

        if ($plan['default'] !== null) {
            DB::table('addresses')->where('account_id', $accountId)->where('id', $plan['default'])->update(['default_marker' => 1]);
        }

        return $plan;
    }
}
