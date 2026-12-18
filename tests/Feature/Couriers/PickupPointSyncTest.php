<?php

namespace Tests\Feature\Couriers;

use App\Console\Commands\SyncCouriers;
use App\Couriers\CourierSyncRun;
use App\Couriers\Events\PickupPointsSynced;
use App\Couriers\PickupPointSyncer;
use App\Couriers\SyncCourierPointsJob;
use App\Services\Exceptions\UnknownShippingCarrierException;
use App\Services\ShippingProviderResolver;
use App\Settings\Contracts\SiteSettingsRepository;
use EasyCo\CourierBoxNow\BoxNowCatalogue;
use EasyCo\CourierBoxNow\Tests\FakeCourierHttp;
use EasyCo\Shipping\Carrier\CourierCredentials;
use EasyCo\Shipping\Carrier\CourierResponse;
use EasyCo\Shipping\Carrier\PickupPoint;
use EasyCo\Shipping\Carrier\PickupPointBatch;
use EasyCo\Shipping\Carrier\PickupPointKind;
use EasyCo\Shipping\Contracts\CourierHttp;
use EasyCo\Shipping\Contracts\PickupPointCatalogue;
use EasyCo\Shipping\Contracts\PickupPointRepository;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\EnablesBoxNow;
use Tests\TestCase;

/** courier-integration-design.md §3.4-3.5: the sync, with a fake CourierHttp and the fixture: no network. */
class PickupPointSyncTest extends TestCase
{
    use EnablesBoxNow;
    use RefreshDatabase;

    private FakeCourierHttp $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new FakeCourierHttp;
        $this->app->instance(CourierHttp::class, $this->http);
    }

    private function sync(string $trigger = 'cli'): ?CourierSyncRun
    {
        return app(PickupPointSyncer::class)->run('boxnow', $trigger);
    }

    private function answer(string $body, int $status = 200): void
    {
        $this->http->answer(new CourierResponse($status, $body));
    }

    /** @return string a locker list of $count valid lockers, ids 1..$count (optionally only those in $ids) */
    private function list(int $count, ?array $ids = null, string $titlePrefix = 'Locker'): string
    {
        $items = [];

        foreach ($ids ?? range(1, $count) as $id) {
            $items[] = ['id' => (string) $id, 'type' => 'apm', 'title' => "{$titlePrefix} {$id}", 'addressLine1' => "Test Street {$id}", 'addressLine2' => '1000 Sofia', 'lat' => '42.7', 'lng' => '23.3'];
        }

        return (string) json_encode(['data' => $items]);
    }

    private function active(): int
    {
        return DB::table('shipping_pickup_points')->where('carrier_code', 'boxnow')->where('is_active', 1)->count();
    }

    public function test_a_first_sync_into_an_empty_table_stores_the_points_and_links_them_to_settlements(): void
    {
        $this->enableBoxNow();
        $this->answer($this->boxNowFixture());

        $run = $this->sync('manual');

        $this->assertSame('ok', $run->outcome);
        $this->assertSame([3, 3, 0, 0, 0, 0], [$run->seen, $run->new_count, $run->changed, $run->deactivated, $run->skipped, $run->unmapped]);
        $this->assertNull($run->error_code);
        $this->assertSame('manual', $run->trigger);
        $this->assertNotNull($run->finished_at);
        $this->assertSame(3, $this->active());

        $row = DB::table('shipping_pickup_points')->where('external_ref', '2')->first();
        $this->assertSame('locker', $row->kind);
        $this->assertSame('apm', $row->courier_type);
        $this->assertSame('BOX NOW Sofia Lozenets', $row->name);
        $this->assertSame('София', $row->settlement_name);
        $this->assertSame('1421', $row->postcode);
        $this->assertSame('{"state": "boxnow-ready"}', $row->features);
        $this->assertNotNull($row->first_seen_at);
        $this->assertNull($row->deactivated_at);
        $this->assertEquals(42.6741, (float) $row->latitude);

        // Linked by postcode + name (Plovdiv, 4000) and by the one Sofia settlement (1421 is not in the postcode file).
        $names = DB::table('shipping_pickup_points as p')->join('shipping_settlements as s', 's.id', '=', 'p.settlement_id')->orderBy('p.external_ref')->pluck('s.name', 'p.external_ref')->all();
        $this->assertSame(['17' => 'Пловдив', '2' => 'София', '31' => 'Варна'], $names);
    }

    public function test_malformed_items_make_the_run_partial(): void
    {
        $this->enableBoxNow();
        $items = json_decode($this->boxNowFixture(), true)['data'];
        $items[] = ['type' => 'apm', 'name' => 'No id', 'addressLine1' => 'x', 'addressLine2' => 'София'];
        $this->answer((string) json_encode(['data' => $items]));

        $run = $this->sync();

        $this->assertSame(['partial', 3, 1], [$run->outcome, $run->seen, $run->skipped]);
    }

    public function test_an_identical_second_sync_changes_nothing(): void
    {
        $this->enableBoxNow();
        $this->answer($this->list(10));
        $this->answer($this->list(10));

        $this->sync();
        $before = DB::table('shipping_pickup_points')->orderBy('id')->get();
        $run = $this->sync();

        $this->assertSame('ok', $run->outcome);
        $this->assertSame([10, 0, 0, 0], [$run->seen, $run->new_count, $run->changed, $run->deactivated]);
        $this->assertSame(10, DB::table('shipping_pickup_points')->count(), 'no duplicate rows');

        $after = DB::table('shipping_pickup_points')->orderBy('id')->get();
        foreach ($before as $i => $row) {
            $this->assertSame($row->first_seen_at, $after[$i]->first_seen_at);
            $this->assertSame($row->name, $after[$i]->name);
            $this->assertNotSame($row->synced_at, $after[$i]->synced_at, 'seen again, so stamped again');
        }
    }

    public function test_a_changed_point_is_updated_and_keeps_its_first_seen_time(): void
    {
        $this->enableBoxNow();
        $this->answer($this->list(10));
        $this->answer($this->list(10, null, 'Renamed'));

        $this->sync();
        $first = DB::table('shipping_pickup_points')->where('external_ref', '3')->first();
        $run = $this->sync();

        $this->assertSame([0, 10], [$run->new_count, $run->changed]);
        $row = DB::table('shipping_pickup_points')->where('external_ref', '3')->first();
        $this->assertSame('Renamed 3', $row->name);
        $this->assertSame($first->first_seen_at, $row->first_seen_at);
        $this->assertSame($first->id, $row->id);
    }

    public function test_an_unseen_point_is_deactivated_never_deleted_and_comes_back_when_listed_again(): void
    {
        $this->enableBoxNow();
        $this->answer($this->list(10));
        $this->answer($this->list(0, [1, 2, 3, 4, 5, 6, 7, 8, 9]));
        $this->answer($this->list(10));

        $this->sync();
        $run = $this->sync();

        $this->assertSame(1, $run->deactivated);
        $this->assertSame('ok', $run->outcome);
        $gone = DB::table('shipping_pickup_points')->where('external_ref', '10')->first();
        $this->assertNotNull($gone, 'the row is kept (history)');
        $this->assertSame(0, (int) $gone->is_active);
        $this->assertNotNull($gone->deactivated_at);
        $this->assertSame(9, $this->active());

        $run = $this->sync();

        $back = DB::table('shipping_pickup_points')->where('external_ref', '10')->first();
        $this->assertSame(1, (int) $back->is_active);
        $this->assertNull($back->deactivated_at);
        $this->assertSame($gone->first_seen_at, $back->first_seen_at);
        $this->assertSame([0, 1, 0], [$run->new_count, $run->changed, $run->deactivated], 'a reactivation is a change');
    }

    public function test_the_circuit_breaker_refuses_a_list_under_80_percent_and_deactivates_nothing(): void
    {
        $this->enableBoxNow();
        $this->answer($this->list(10));
        $this->answer($this->list(0, [1, 2, 3, 4, 5, 6, 7]));   // 70 %
        $this->answer($this->list(0, [1, 2, 3, 4, 5, 6, 7, 8])); // exactly 80 %: allowed

        $this->sync();
        $before = DB::table('shipping_pickup_points')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $run = $this->sync();

        $this->assertSame('refused_shrink', $run->outcome);
        $this->assertSame('shrink', $run->error_code);
        $this->assertSame([7, 0, 0, 0], [$run->seen, $run->new_count, $run->changed, $run->deactivated]);
        $this->assertSame($before, DB::table('shipping_pickup_points')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'nothing was touched');
        $this->assertSame(10, $this->active());

        $run = $this->sync();

        $this->assertSame('ok', $run->outcome);
        $this->assertSame(2, $run->deactivated);
        $this->assertSame(8, $this->active());
    }

    public function test_an_empty_answer_after_a_filled_table_is_refused_but_an_empty_first_sync_is_allowed(): void
    {
        $this->enableBoxNow();
        $this->answer('{"data": []}');

        $first = $this->sync();
        $this->assertSame('ok', $first->outcome, 'nothing to compare with');
        $this->assertSame(0, DB::table('shipping_pickup_points')->count());

        $this->answer($this->list(10));
        $this->answer('{"data": []}');
        $this->sync();
        $run = $this->sync();

        $this->assertSame('refused_shrink', $run->outcome);
        $this->assertSame(10, $this->active(), 'a courier that returns nothing never empties the checkout');
    }

    public function test_a_failed_download_is_recorded_with_a_closed_code_and_keeps_the_last_good_list(): void
    {
        $this->enableBoxNow();
        $this->answer($this->list(10));
        $this->answer('secret upstream text', 503);
        $this->answer('this is not a list');

        $this->sync();

        $run = $this->sync();
        $this->assertSame('failed', $run->outcome);
        $this->assertSame('courier_unavailable', $run->error_code);

        $run = $this->sync();
        $this->assertSame('failed', $run->outcome);
        $this->assertSame('invalid_response', $run->error_code);

        $this->assertSame(10, $this->active());

        foreach (CourierSyncRun::all() as $row) {
            $this->assertStringNotContainsString('secret upstream text', json_encode($row->getAttributes()));
            $this->assertStringNotContainsString(self::FAKE_SECRET, json_encode($row->getAttributes()));
            $this->assertStringNotContainsString(self::FAKE_API_HOST, json_encode($row->getAttributes()));
        }
    }

    public function test_more_than_one_chunk_of_points_is_stored_in_full(): void
    {
        $this->enableBoxNow();
        $this->answer($this->list(1203));

        $run = $this->sync();

        $this->assertSame(1203, $run->new_count);
        $this->assertSame(1203, $this->active());
        $this->assertSame(500, PickupPointSyncer::CHUNK);
    }

    public function test_a_reference_the_table_cannot_hold_and_a_repeated_reference_are_skipped_and_counted(): void
    {
        $this->enableBoxNow();
        $point = fn (string $ref, string $name = 'Locker') => new PickupPoint('boxnow', $ref, $name, 'BG', 'Sofia', 'Street 1', PickupPointKind::LOCKER);
        $this->app->instance('shipping.carrier.boxnow.pickup', new class([$point('A1'), $point('A1', 'Twice'), $point(str_repeat('x', 65)), $point('A2')]) implements PickupPointCatalogue
        {
            public function __construct(private array $points) {}

            public function allPoints(CourierCredentials $credentials, string $countryCode): PickupPointBatch
            {
                return new PickupPointBatch($this->points, 1);
            }

            public function settlements(CourierCredentials $credentials, string $countryCode): array
            {
                return [];
            }
        });

        $run = $this->sync();

        $this->assertSame(2, $run->seen);
        $this->assertSame(3, $run->skipped, 'one the catalogue counted, one repeat, one too long');
        $this->assertSame(['A1', 'A2'], DB::table('shipping_pickup_points')->orderBy('external_ref')->pluck('external_ref')->all());
        $this->assertSame('Locker', DB::table('shipping_pickup_points')->where('external_ref', 'A1')->value('name'), 'the first one wins');
    }

    /** @param list<PickupPoint> $points a catalogue that hands the sync exactly these points */
    private function catalogueOf(array $points): void
    {
        $this->app->instance('shipping.carrier.boxnow.pickup', new class($points) implements PickupPointCatalogue
        {
            /** @param list<PickupPoint> $points */
            public function __construct(private array $points) {}

            public function allPoints(CourierCredentials $credentials, string $countryCode): PickupPointBatch
            {
                return new PickupPointBatch($this->points, 0);
            }

            public function settlements(CourierCredentials $credentials, string $countryCode): array
            {
                return [];
            }
        });
    }

    /** @param array<string, mixed> $override */
    private function pointOf(string $ref, array $override = []): PickupPoint
    {
        return new PickupPoint(...($override + ['carrierCode' => 'boxnow', 'reference' => $ref, 'name' => 'Locker '.$ref, 'countryCode' => 'BG', 'settlement' => 'Sofia', 'addressLine' => 'Street 1', 'kind' => PickupPointKind::LOCKER, 'postcode' => '1000']));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function badPoints(): array
    {
        return [
            'a control character in the name' => [['name' => "Locker\nSecond line"]],
            'a bidirectional override in the address' => [['addressLine' => "Street \u{202E}1"]],
            'a control character in the settlement' => [['settlement' => "Sofia\x00"]],
            'a settlement wider than its column' => [['settlement' => str_repeat('S', 121)]],
            'a courier type wider than its column (16)' => [['courierType' => str_repeat('t', 17)]],
            'a courier type with a control character' => [['courierType' => "a\tb"]],
            'an external id wider than its column (64)' => [['externalId' => str_repeat('9', 65)]],
            'a reference that is not plain text' => [['reference' => "ref\x07"]],
        ];
    }

    #[DataProvider('badPoints')]
    public function test_a_point_with_a_bad_value_is_skipped_and_counted_and_the_good_ones_are_written(array $override): void
    {
        $this->enableBoxNow();
        $this->catalogueOf([$this->pointOf('G1'), $this->pointOf('BAD', $override), $this->pointOf('G2', ['postcode' => null]), $this->pointOf('G3', ['courierType' => str_repeat('t', 16), 'externalId' => str_repeat('9', 64), 'name' => str_repeat('N', 255)])]);

        $run = $this->sync();

        $this->assertSame(['partial', 3, 1, null], [$run->outcome, $run->seen, $run->skipped, $run->error_code], 'the bad point is skipped and counted, the run goes on');
        $this->assertSame(['G1', 'G2', 'G3'], DB::table('shipping_pickup_points')->orderBy('external_ref')->pluck('external_ref')->all());
        $this->assertSame(3, $run->new_count);
    }

    /** @return array<string, array{string}> */
    public static function badPostcodes(): array
    {
        return ['five digits' => ['12345'], 'letters' => ['SW1A'], 'three digits' => ['100'], 'wider than its column' => ['1000000000000'], 'a hyphen inside' => ['10-00'], 'a script' => ['<b>1</b>']];
    }

    #[DataProvider('badPostcodes')]
    public function test_a_bad_postcode_costs_only_the_postcode_the_point_is_kept_without_one(string $postcode): void
    {
        $this->enableBoxNow();
        $this->catalogueOf([$this->pointOf('G1'), $this->pointOf('P1', ['postcode' => $postcode, 'name' => 'Kept locker']), $this->pointOf('G2')]);
        Log::spy();

        $run = $this->sync();

        $this->assertSame([CourierSyncRun::OK, 3, 0, 3, null], [$run->outcome, $run->seen, $run->skipped, $run->new_count, $run->error_code], 'nothing is skipped: the run is not partial');
        $row = DB::table('shipping_pickup_points')->where('external_ref', 'P1')->first();
        $this->assertSame('Kept locker', $row->name);
        $this->assertNull($row->postcode, 'the point is stored with no postcode');
        $this->assertSame('1000', DB::table('shipping_pickup_points')->where('external_ref', 'G1')->value('postcode'), 'a good postcode is kept as it was');
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'Courier points kept without a bad postcode.' && $context === ['carrier' => 'boxnow', 'cleaned' => 1])->once();
    }

    public function test_a_bad_postcode_does_not_save_a_point_that_fails_another_check(): void
    {
        $this->enableBoxNow();
        $this->catalogueOf([$this->pointOf('G1'), $this->pointOf('P1', ['postcode' => '12345', 'name' => "bad\nname"])]);
        Log::spy();

        $run = $this->sync();

        $this->assertSame([CourierSyncRun::PARTIAL, 1, 1], [$run->outcome, $run->seen, $run->skipped]);
        $this->assertSame(['G1'], DB::table('shipping_pickup_points')->pluck('external_ref')->all());
        Log::shouldNotHaveReceived('info', fn (string $message): bool => $message === 'Courier points kept without a bad postcode.');
    }

    public function test_the_eighty_percent_rule_counts_the_valid_points_only(): void
    {
        $this->enableBoxNow();
        $this->answer($this->list(10));
        $this->sync();
        $this->assertSame(10, $this->active());

        // Ten points come back, but three of them are bad: 7 valid are 70 % of the 10 that are active, so the run is refused and nothing is deactivated.
        $this->catalogueOf(array_map(fn (int $n): PickupPoint => $this->pointOf((string) $n, $n > 7 ? ['name' => "bad\nname"] : []), range(1, 10)));
        $run = $this->sync();

        $this->assertSame([CourierSyncRun::REFUSED_SHRINK, 7, 3], [$run->outcome, $run->seen, $run->skipped]);
        $this->assertSame(10, $this->active(), 'nothing is deactivated');

        // Nine valid of ten come back (90 %): the run goes on and writes them.
        $this->catalogueOf(array_map(fn (int $n): PickupPoint => $this->pointOf((string) $n, $n === 10 ? ['name' => "bad\nname"] : []), range(1, 10)));
        $run = $this->sync();

        $this->assertSame([CourierSyncRun::PARTIAL, 9, 1], [$run->outcome, $run->seen, $run->skipped]);
        $this->assertSame(9, $this->active());
    }

    public function test_the_limits_the_sync_checks_are_the_widths_of_the_real_columns(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('column widths are read from information_schema (MySQL / MariaDB)');
        }

        $widths = DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', DB::getDatabaseName())->where('TABLE_NAME', 'shipping_pickup_points')
            ->pluck('CHARACTER_MAXIMUM_LENGTH', 'COLUMN_NAME')->map(fn ($w): int => (int) $w)->all();

        $expected = [
            'external_ref' => PickupPointRepository::MAX_REFERENCE,
            'external_id' => PickupPointRepository::MAX_EXTERNAL_ID,
            'courier_type' => PickupPointRepository::MAX_COURIER_TYPE,
            'name' => PickupPointRepository::MAX_NAME,
            'settlement_name' => PickupPointRepository::MAX_SETTLEMENT,
            'postcode' => PickupPointRepository::MAX_POSTCODE,
            'address_line' => PickupPointRepository::MAX_ADDRESS,
        ];

        $actual = array_intersect_key($widths, $expected);
        ksort($actual);
        ksort($expected);

        $this->assertSame($expected, $actual);
    }

    public function test_a_sync_announces_itself_only_when_it_changed_the_table(): void
    {
        $this->enableBoxNow();
        Event::fake([PickupPointsSynced::class]);
        $this->answer($this->list(10));
        $this->answer($this->list(0, [1, 2]));
        $this->answer('x', 500);

        $this->sync();
        Event::assertDispatchedTimes(PickupPointsSynced::class, 1);

        $this->sync(); // refused_shrink
        $this->sync(); // failed
        Event::assertDispatchedTimes(PickupPointsSynced::class, 1);
    }

    public function test_a_disabled_courier_is_never_called_and_never_recorded(): void
    {
        // Installed, never enabled: the fake has no answer queued, so any call would fail the test loudly.
        $this->assertNull($this->sync());
        $this->assertSame([], $this->http->calls);
        $this->assertSame(0, CourierSyncRun::count());

        $this->enableBoxNow();
        $this->app->make(SiteSettingsRepository::class)->forget('couriers.boxnow.enabled');
        $this->assertNull($this->sync());
        $this->assertSame([], $this->http->calls);
    }

    public function test_a_disabled_courier_is_unknown_to_the_resolver_and_an_enabled_one_resolves(): void
    {
        $resolver = app(ShippingProviderResolver::class);

        try {
            $resolver->pickupPointCatalogue('boxnow');
            $this->fail('an installed but disabled courier must be unreachable');
        } catch (UnknownShippingCarrierException) {
            $this->addToAssertionCount(1);
        }

        $this->enableBoxNow();

        $this->assertInstanceOf(BoxNowCatalogue::class, $resolver->pickupPointCatalogue('boxnow'));
    }

    public function test_the_command_queues_only_enabled_couriers_and_refuses_a_disabled_one(): void
    {
        Queue::fake();

        $this->artisan('couriers:sync')->assertSuccessful();
        Queue::assertNothingPushed();

        $this->artisan('couriers:sync boxnow')->assertFailed();
        $this->artisan('couriers:sync nobody')->assertFailed();
        Queue::assertNothingPushed();

        $this->enableBoxNow();

        $this->artisan('couriers:sync')->assertSuccessful();
        Queue::assertPushed(SyncCourierPointsJob::class, fn (SyncCourierPointsJob $job): bool => $job->carrierCode === 'boxnow' && $job->trigger === 'schedule');
        Queue::assertPushedTimes(SyncCourierPointsJob::class, 1);
    }

    public function test_the_job_carries_only_the_carrier_code_and_runs_the_sync(): void
    {
        $this->enableBoxNow();
        $this->answer($this->list(10));

        $job = new SyncCourierPointsJob('boxnow', 'manual');
        $this->assertStringNotContainsString(self::FAKE_SECRET, serialize($job));
        $this->assertSame(['carrierCode', 'trigger'], array_values(array_intersect(array_keys(get_object_vars($job)), ['carrierCode', 'trigger', 'secret', 'credentials'])));

        dispatch_sync($job);

        $this->assertSame(10, $this->active());
        $this->assertSame('manual', CourierSyncRun::first()->trigger);
    }

    public function test_the_command_can_run_the_sync_in_process(): void
    {
        $this->enableBoxNow();
        $this->answer($this->list(10));

        $this->artisan('couriers:sync boxnow --now')->assertSuccessful();

        $this->assertSame(10, $this->active());
        $this->assertSame('cli', CourierSyncRun::first()->trigger);
        $this->assertTrue(class_exists(SyncCouriers::class));
    }

    public function test_the_sync_is_scheduled_nightly_at_0340_without_overlapping(): void
    {
        $events = array_values(array_filter(
            app(Schedule::class)->events(),
            static fn ($event): bool => str_contains((string) $event->command, 'couriers:sync'),
        ));

        $this->assertCount(2, $events);

        $nightly = array_values(array_filter($events, static fn ($e): bool => ! str_contains((string) $e->command, '--settlements')));
        $weekly = array_values(array_filter($events, static fn ($e): bool => str_contains((string) $e->command, '--settlements')));

        $this->assertSame('40 3 * * *', $nightly[0]->expression);
        $this->assertTrue($nightly[0]->withoutOverlapping);
        $this->assertSame('0 4 * * 0', $weekly[0]->expression, 'Sunday 04:00, COUR-1b');
        $this->assertTrue($weekly[0]->withoutOverlapping);

        foreach ($events as $event) {
            $this->assertStringNotContainsString('boxnow', (string) $event->command, 'one entry for all enabled couriers; a disabled one is simply not queued by it');
        }
    }

    public function test_a_postcode_with_a_space_is_kept_in_its_normal_form(): void
    {
        $this->enableBoxNow();
        $this->catalogueOf([$this->pointOf('G1'), $this->pointOf('S1', ['postcode' => ' 1 000 '])]);
        Log::spy();

        $run = $this->sync();

        $this->assertSame(CourierSyncRun::OK, $run->outcome);
        $this->assertSame('1000', DB::table('shipping_pickup_points')->where('external_ref', 'S1')->value('postcode'), 'VAL-3b: the one rule, so «1 000» is «1000»');
        Log::shouldNotHaveReceived('info', fn (string $message): bool => $message === 'Courier points kept without a bad postcode.');
    }
}
