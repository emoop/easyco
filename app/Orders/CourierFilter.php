<?php

namespace App\Orders;

use App\Couriers\CourierDirectory;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * COUR-3a.6 part G: the «Куриер» column text and filter of the orders list.
 *
 * The stored `orders.carrier_code` is NOT uniform: a code (`speedy`), a display name in either language («Спиди», «Speedy»), a different spelling
 * (`BOX NOW`, `boxnow`), a free text, null or an empty string. So the filter never compares the column to a code. It reads the DISTINCT stored values
 * once per call, maps each through CourierDirectory::canonicalCode() (the one mapping that already exists), and filters with `whereIn` on the RAW values
 * that belong to the chosen couriers. Three kinds of choice:
 *   - an installed courier's code (its stored values, in any of its spellings);
 *   - `other`: a non-empty stored value that matches no installed courier;
 *   - `none`: null, empty or blank.
 */
final class CourierFilter
{
    public const OTHER = 'other';

    public const NONE = 'none';

    public function __construct(private readonly CourierDirectory $couriers) {}

    /** @return array<string, string> choice => label: every installed courier, then «other», then «none» */
    public function options(): array
    {
        $options = [];

        foreach ($this->couriers->installed() as $descriptor) {
            $options[$descriptor->code()] = (string) ($this->couriers->displayName($descriptor->code()) ?? $descriptor->code());
        }

        $options[self::OTHER] = (string) __('orders.filters.courier_other');
        $options[self::NONE] = (string) __('orders.filters.courier_none');

        return $options;
    }

    /** What the column shows: the courier's display name for an integrated courier, the stored text for any other, «—» for none. */
    public function display(?string $stored): string
    {
        if ($stored === null || trim($stored) === '') {
            return '—';
        }

        return (string) ($this->couriers->displayName($stored) ?? $stored);
    }

    /** @param list<string> $choices */
    public function apply(EloquentBuilder|QueryBuilder $query, array $choices): void
    {
        $choices = array_values(array_intersect($choices, array_keys($this->options())));

        if ($choices === []) {
            return;
        }

        $installed = array_map(static fn ($d): string => $d->code(), $this->couriers->installed());
        $raw = [];

        foreach (DB::table('orders')->whereNotNull('carrier_code')->where('carrier_code', '!=', '')->distinct()->pluck('carrier_code') as $stored) {
            $stored = (string) $stored;

            if (trim($stored) === '') {
                continue;
            }

            $code = (string) $this->couriers->canonicalCode($stored);
            $bucket = in_array($code, $installed, true) ? $code : self::OTHER;

            if (in_array($bucket, $choices, true)) {
                $raw[] = $stored;
            }
        }

        $query->where(function ($inner) use ($choices, $raw): void {
            if ($raw !== []) {
                $inner->whereIn('orders.carrier_code', $raw);
            }

            if (in_array(self::NONE, $choices, true)) {
                $inner->orWhereNull('orders.carrier_code')->orWhereRaw("TRIM(orders.carrier_code) = ''");
            }

            if ($raw === [] && ! in_array(self::NONE, $choices, true)) {
                $inner->whereRaw('1 = 0');
            }
        });
    }
}
