<?php

namespace App\Couriers;

use App\Support\BgPostcodes;
use App\Support\BgRegions;
use Illuminate\Support\Facades\DB;

/**
 * What the two public read endpoints answer (COUR-2a, design §4.3): the settlements in which a courier has an offerable point, and
 * those points. Local tables only; "offerable" is OfferablePickupPoints' definition and nowhere else.
 *
 * THE SETTLEMENT KEY the search returns and the points call takes:
 *   `<digits>`        a row of `shipping_settlements` (its id);
 *   `n:<name key>`    points that have NO settlement row (BOX NOW has a few dozen: GeoNames gaps and shared names): the key is
 *                     BgPostcodes::normalise() of the name as the courier wrote it, and the item shows that name, no oblast.
 * The two shapes cannot collide: an id is digits only, the other starts with `n:`.
 */
final class PickupPointLists
{
    public const MAX_SETTLEMENTS = 20;

    /** A settlement with hundreds of points is still one list; the ceiling only stops a runaway table. */
    public const MAX_POINTS = 500;

    private const POINT_COLUMNS = ['p.id', 'p.external_ref', 'p.kind', 'p.name', 'p.address_line', 'p.postcode', 'p.latitude', 'p.longitude'];

    public function __construct(private readonly OfferablePickupPoints $offerable) {}

    /**
     * @return list<array{id: string, name: string, region: ?string, postcode: ?string, is_split: bool, points: int}>|null null = the courier is not on, or the kind is unknown
     */
    public function settlements(?string $carrier, string $kind, string $q): ?array
    {
        // COUR-2a.4: `address` = every settlement (the place of a street address), no courier, no points
        if ($kind === 'address') {
            return $this->allSettlements($q);
        }

        $base = $carrier === null ? null : $this->offerable->query($carrier, $kind);

        if ($base === null) {
            return null;
        }

        $digits = preg_match('/^\d{2,12}$/D', $q) === 1;
        $key = $digits ? '' : BgPostcodes::normalise($q);

        if (! $digits && $key === '') {
            return [];
        }

        $items = [];

        $mapped = (clone $base)
            ->join('shipping_settlements as s', 's.id', '=', 'p.settlement_id')
            ->when($digits, static fn ($query) => $query->where('s.postcodes', 'like', '%"'.$q.'%'), static fn ($query) => $query->where('s.name_key', 'like', $key.'%'))
            ->groupBy('s.id', 's.name', 's.name_key', 's.region_code', 's.postcodes', 's.is_split')
            ->select('s.id', 's.name', 's.name_key', 's.region_code', 's.postcodes', 's.is_split', DB::raw('COUNT(p.id) as points'))
            ->get()->keyBy('id');

        // CHK-PP-2: one place is one result: the unlinked points that belong to a settlement (unlinkedAssignment()) count in it, whether or not it has linked ones
        $assignment = $this->unlinkedAssignment($carrier);
        $merged = [];

        foreach ($assignment === [] ? [] : (clone $base)->whereIn('p.id', array_keys($assignment))->pluck('p.id') as $id) {
            $merged[$assignment[$id]] = ($merged[$assignment[$id]] ?? 0) + 1;
        }

        $missing = array_diff(array_keys($merged), $mapped->keys()->all());

        if ($missing !== []) {
            $extra = DB::table('shipping_settlements as s')->whereIn('s.id', $missing)
                ->when($digits, static fn ($query) => $query->where('s.postcodes', 'like', '%"'.$q.'%'), static fn ($query) => $query->where('s.name_key', 'like', $key.'%'))
                ->select('s.id', 's.name', 's.name_key', 's.region_code', 's.postcodes', 's.is_split', DB::raw('0 as points'))
                ->get();

            foreach ($extra as $row) {
                $mapped->put($row->id, $row);
            }
        }

        foreach ($mapped as $row) {
            $postcodes = json_decode((string) $row->postcodes, true);
            $region = (string) $row->region_code === '' ? null : BgRegions::name((string) $row->region_code);

            $items[] = [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'region' => $region,
                'postcode' => is_array($postcodes) && $postcodes !== [] ? (string) reset($postcodes) : null,
                'is_split' => (bool) $row->is_split,
                'type' => null,
                'points' => (int) $row->points + ($merged[(int) $row->id] ?? 0),
                '_key' => (string) $row->name_key,
            ];
        }

        // Points with no settlement row are grouped by the name the courier wrote; the names are few, so the prefix test is done here
        // on the normalised form (the table holds no normalised copy). A postcode search never reaches them (they have none).
        $names = $digits ? [] : (clone $base)->whereNull('p.settlement_id')->whereNotIn('p.id', array_keys($assignment))->groupBy('p.settlement_name')->select('p.settlement_name', DB::raw('COUNT(p.id) as points'))->get();
        $byKey = [];

        foreach ($names as $row) {
            $nameKey = BgPostcodes::normalise((string) $row->settlement_name);

            if ($nameKey === '' || ! str_starts_with($nameKey, $key)) {
                continue;
            }

            $byKey[$nameKey] ??= ['name' => (string) $row->settlement_name, 'points' => 0];
            $byKey[$nameKey]['points'] += (int) $row->points;
        }

        foreach ($byKey as $nameKey => $group) {
            $items[] = ['id' => 'n:'.$nameKey, 'name' => $group['name'], 'region' => null, 'postcode' => null, 'is_split' => false, 'type' => null, 'points' => $group['points'], '_key' => (string) $nameKey];
        }

        // exact name first, then the most points, then the name
        usort($items, static fn (array $a, array $b): int => [$b['_key'] === $key, $b['points'], $a['name'], $a['id']] <=> [$a['_key'] === $key, $a['points'], $b['name'], $b['id']]);

        return array_map(static function (array $item): array {
            unset($item['_key']);

            return $item;
        }, array_slice($items, 0, self::MAX_SETTLEMENTS));
    }

    /**
     * CHK-PP-2: which settlement each UNLINKED point (no `settlement_id`) of a courier belongs to, for reading only: nothing stored changes. Never a guess:
     *   - the candidates are the settlements of the SAME name key in which this courier has linked points; one candidate = that one;
     *   - several: the point's postcode (exactly, else its first three digits), then the region of that postcode, must leave exactly one;
     *   - none linked by this courier: the settlements of that name, and the postcode must single one out (the name alone is not enough);
     *   - otherwise the point stays in its own `n:` group.
     * The kind asked does not change the answer.
     *
     * @return array<int, int> point id => settlement id
     */
    private function unlinkedAssignment(string $carrier): array
    {
        $base = $this->offerable->query($carrier, 'pickup');
        $unlinked = $base === null ? [] : (clone $base)->whereNull('p.settlement_id')->get(['p.id', 'p.settlement_name', 'p.postcode'])->all();

        if ($unlinked === []) {
            return [];
        }

        $keys = array_values(array_unique(array_filter(array_map(static fn (object $point): string => BgPostcodes::normalise((string) $point->settlement_name), $unlinked))));
        $rows = DB::table('shipping_settlements')->whereIn('name_key', $keys)->get(['id', 'name_key', 'region_code', 'postcodes']);
        $linked = $rows->isEmpty() ? [] : (clone $base)->whereIn('p.settlement_id', $rows->pluck('id')->all())->distinct()->pluck('p.settlement_id')->map(static fn ($id): int => (int) $id)->flip()->all();
        $byName = $rows->groupBy('name_key');
        $assignment = [];

        foreach ($unlinked as $point) {
            $named = $byName->get(BgPostcodes::normalise((string) $point->settlement_name));

            if ($named === null) {
                continue;
            }

            $withPoints = $named->filter(static fn (object $row): bool => isset($linked[(int) $row->id]))->values()->all();
            $postcode = trim((string) $point->postcode);

            $found = match (true) {
                count($withPoints) === 1 => $withPoints[0],
                $withPoints !== [] => $this->singledOut($withPoints, $postcode, (string) $point->settlement_name, true),
                default => $this->singledOut($named->values()->all(), $postcode, (string) $point->settlement_name, false),
            };

            if ($found !== null) {
                $assignment[(int) $point->id] = (int) $found->id;
            }
        }

        return $assignment;
    }

    /**
     * The ONE candidate the postcode (exact, then its first three digits), then optionally the region, points at; null when none or several.
     *
     * @param  list<object>  $candidates
     */
    private function singledOut(array $candidates, string $postcode, string $name, bool $byRegion): ?object
    {
        if (! BgPostcodes::isPostcode($postcode)) {
            return null;
        }

        $codes = static fn (object $row): array => array_map('strval', (array) json_decode((string) $row->postcodes, true));

        foreach ([
            static fn (object $row): bool => in_array($postcode, $codes($row), true),
            static fn (object $row): bool => array_filter($codes($row), static fn (string $code): bool => substr($code, 0, 3) === substr($postcode, 0, 3)) !== [],
        ] as $test) {
            $match = array_values(array_filter($candidates, $test));

            if (count($match) === 1) {
                return $match[0];
            }
        }

        if ($byRegion) {
            $regions = BgPostcodes::regionCodesOfPostcodeAndName($postcode, $name);
            $match = array_values(array_filter($candidates, static fn (object $row): bool => in_array((string) $row->region_code, $regions, true)));

            if (count($match) === 1) {
                return $match[0];
            }
        }

        return null;
    }

    /**
     * COUR-2a.6: what the page needs to tell «your place is wrong» from «your place is right, this courier has no point of this kind there». Computed ONLY for an
     * empty answer (no extra query otherwise), additive (`data` keeps its shape).
     *   place_exists  the text IS a known settlement (its name, normalised exactly, or one of its postcodes), whatever the courier and the kind;
     *   other_kinds   the kinds this courier DOES offer in that place (only for a courier + kind search; omitted when there are none).
     *
     * @return array{place_exists: bool, other_kinds?: list<string>}
     */
    public function emptyMeta(?string $carrier, string $kind, string $q): array
    {
        $digits = preg_match('/^\d{2,12}$/D', $q) === 1;
        $key = $digits ? '' : BgPostcodes::normalise($q);

        if (! $digits && $key === '') {
            return ['place_exists' => false];
        }

        $ids = DB::table('shipping_settlements as s')
            ->when($digits, static fn ($query) => $query->where('s.postcodes', 'like', '%"'.$q.'"%'), static fn ($query) => $query->where('s.name_key', $key))
            ->limit(50)->pluck('s.id')->all();

        if ($ids === []) {
            return ['place_exists' => false];
        }

        $meta = ['place_exists' => true];

        if ($carrier !== null && $kind !== 'address') {
            $others = [];

            foreach (['office', 'locker'] as $other) {
                $query = $other === $kind || $kind === 'pickup' ? null : $this->offerable->query($carrier, $other);

                $unlinked = $query === null ? [] : array_keys(array_intersect($this->unlinkedAssignment($carrier), array_map('intval', $ids)));

                if ($query !== null && (clone $query)->where(static fn ($where) => $where->whereIn('p.settlement_id', $ids)->orWhereIn('p.id', $unlinked))->exists()) {
                    $others[] = $other;
                }
            }

            if ($others !== []) {
                $meta['other_kinds'] = $others;
            }
        }

        return $meta;
    }

    /**
     * Every settlement (the place of a street address), by the start of its name or by postcode. `type` («гр.» / «с.») is not stored yet: null.
     *
     * @return list<array{id: string, name: string, region: ?string, postcode: ?string, is_split: bool, type: ?string, points: ?int}>
     */
    private function allSettlements(string $q): array
    {
        $digits = preg_match('/^\d{2,12}$/D', $q) === 1;
        $key = $digits ? '' : BgPostcodes::normalise($q);

        if (! $digits && $key === '') {
            return [];
        }

        $rows = DB::table('shipping_settlements as s')
            ->when($digits, static fn ($query) => $query->where('s.postcodes', 'like', '%"'.$q.'%'), static fn ($query) => $query->where('s.name_key', 'like', $key.'%'))
            ->select('s.id', 's.name', 's.name_key', 's.region_code', 's.postcodes', 's.is_split')
            ->orderByRaw('s.name_key = ? DESC', [$key])->orderBy('s.name')->orderBy('s.id')
            ->limit(self::MAX_SETTLEMENTS)
            ->get();

        return $rows->map(static function (object $row): array {
            $postcodes = json_decode((string) $row->postcodes, true);

            return [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'region' => (string) $row->region_code === '' ? null : BgRegions::name((string) $row->region_code),
                'postcode' => is_array($postcodes) && $postcodes !== [] ? (string) reset($postcodes) : null,
                'is_split' => (bool) $row->is_split,
                'type' => null,
                'points' => null,
            ];
        })->all();
    }

    /**
     * @return list<array{id: int, ref: string, kind: string, name: string, address: string, postcode: ?string, lat: ?float, lng: ?float}>|null
     */
    public function points(string $carrier, string $kind, string $settlement): ?array
    {
        $query = $this->offerable->query($carrier, $kind);

        if ($query === null) {
            return null;
        }

        if (preg_match('/^\d{1,18}$/D', $settlement) === 1) {
            $unlinked = array_keys($this->unlinkedAssignment($carrier), (int) $settlement, true);
            $query->where(static fn ($where) => $where->where('p.settlement_id', (int) $settlement)->orWhereIn('p.id', $unlinked));
        } elseif (preg_match('/^n:[a-z0-9]{1,120}$/D', $settlement) === 1) {
            $key = substr($settlement, 2);
            $query->whereNotIn('p.id', array_keys($this->unlinkedAssignment($carrier)));
            $names = (clone $query)->whereNull('p.settlement_id')->distinct()->pluck('p.settlement_name')
                ->filter(static fn ($name): bool => BgPostcodes::normalise((string) $name) === $key)->values()->all();

            if ($names === []) {
                return [];
            }

            $query->whereNull('p.settlement_id')->whereIn('p.settlement_name', $names);
        } else {
            return [];
        }

        return $query->orderBy('p.name')->orderBy('p.id')->limit(self::MAX_POINTS)
            ->select(self::POINT_COLUMNS)
            ->get()
            ->map(self::item(...))->all();
    }

    /**
     * COUR-2b: ONE offerable point by the COURIER's reference (what its map hands back), with the place it is listed under, in the shape of the
     * settlement search. Null = unknown, not offerable (inactive, excluded type, courier off) or not of the asked kind: one answer for all.
     *
     * @return array{point: array<string, mixed>, settlement: array<string, mixed>}|null
     */
    public function one(string $carrier, string $kind, string $ref): ?array
    {
        $row = $this->offerable->query($carrier, $kind)?->where('p.external_ref', $ref)
            ->select([...self::POINT_COLUMNS, 'p.settlement_id', 'p.settlement_name'])->first();

        if ($row === null) {
            return null;
        }

        $id = $row->settlement_id ?? ($this->unlinkedAssignment($carrier)[(int) $row->id] ?? null);
        $place = $id === null ? null : DB::table('shipping_settlements')->where('id', $id)->first(['id', 'name', 'region_code', 'postcodes', 'is_split']);
        $postcodes = $place === null ? [] : (array) json_decode((string) $place->postcodes, true);

        return [
            'point' => self::item($row),
            'settlement' => [
                'id' => $place === null ? 'n:'.BgPostcodes::normalise((string) $row->settlement_name) : (string) $place->id,
                'name' => (string) ($place->name ?? $row->settlement_name),
                'region' => $place === null || (string) $place->region_code === '' ? null : BgRegions::name((string) $place->region_code),
                'postcode' => $postcodes === [] ? null : (string) reset($postcodes),
                'is_split' => (bool) ($place->is_split ?? false),
                'type' => null,
                'points' => null,
            ],
        ];
    }

    /**
     * COUR-2b: what a courier's map needs to open at a chosen place (a key of the settlement search): its name, a postcode and the courier's own
     * id of it. All null for a key with no offerable point.
     *
     * @return array{settlement: ?string, postcode: ?string, settlementRef: ?string}
     */
    public function mapPlace(string $carrier, string $kind, string $settlement): array
    {
        $first = $this->points($carrier, $kind, $settlement)[0] ?? null;

        if ($first === null) {
            return ['settlement' => null, 'postcode' => null, 'settlementRef' => null];
        }

        $row = DB::table(OfferablePickupPoints::TABLE)->where('id', $first['id'])->first(['settlement_name', 'courier_settlement_ref']);
        $place = ctype_digit($settlement) ? DB::table('shipping_settlements')->where('id', (int) $settlement)->first(['name', 'postcodes']) : null;
        $postcodes = $place === null ? [] : (array) json_decode((string) $place->postcodes, true);

        return [
            'settlement' => (string) ($place->name ?? $row->settlement_name),
            'postcode' => $postcodes !== [] ? (string) reset($postcodes) : $first['postcode'],
            'settlementRef' => $row->courier_settlement_ref === null ? null : (string) $row->courier_settlement_ref,
        ];
    }

    /** @return array{id: int, ref: string, kind: string, name: string, address: string, postcode: ?string, lat: ?float, lng: ?float} */
    private static function item(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'ref' => (string) $row->external_ref,
            'kind' => (string) $row->kind,
            'name' => (string) $row->name,
            'address' => (string) $row->address_line,
            'postcode' => $row->postcode === null ? null : (string) $row->postcode,
            'lat' => $row->latitude === null ? null : (float) $row->latitude,
            'lng' => $row->longitude === null ? null : (float) $row->longitude,
        ];
    }
}
