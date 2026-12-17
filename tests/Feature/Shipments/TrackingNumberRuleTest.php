<?php

namespace Tests\Feature\Shipments;

use App\Filament\StaffPanelUser;
use App\Services\Exceptions\TrackingRecordRefusedException;
use App\Services\OrderTrackingRecorder;
use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use App\Shipments\VoucherMessages;
use DateTimeImmutable;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipping\Carrier\CreatedShipment;
use EasyCo\Shipping\Carrier\ShipmentLabel;
use EasyCo\Shipping\Carrier\ShipmentOutcome;
use EasyCo\Shipping\Carrier\ShipmentRequest;
use EasyCo\Shipping\Carrier\TrackingNumber;
use EasyCo\Shipping\Exceptions\InvalidCarrierDataException;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Role;
use EasyCo\Staff\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\InstallsFakeCourierModule;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\Support\FakeModules;
use Tests\Support\MakesLicenceKeys;
use Tests\TestCase;

/**
 * SEC-5d: ONE rule for a tracking number (TrackingNumber), from every source; the recorder checks the right of the staff member who acts; a number a courier answers with
 * that fails the rule is a recorded, clear failure of the attempt, never an exception and never a shipment left `requesting`.
 */
class TrackingNumberRuleTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use FakeModules;
    use InstallsFakeCourierModule;
    use MakesLicenceKeys;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareCourierShop();
    }

    protected function tearDown(): void
    {
        $this->resetFakeModule();
        parent::tearDown();
    }

    private function recorder(): OrderTrackingRecorder
    {
        return app(OrderTrackingRecorder::class);
    }

    private function numberOf(string $orderId): ?string
    {
        $value = DB::table('orders')->where('id', $orderId)->value('tracking_number');

        return $value === null ? null : (string) $value;
    }

    /** @param list<Permission> $permissions */
    private function staffId(array $permissions): int
    {
        $role = Role::create('Custom '.Str::uuid(), $permissions);
        app(RoleRepository::class)->save($role);
        $staff = Staff::create('custom-'.Str::uuid().'@example.com', app(PasswordHasher::class)->hash('password123'), 'Custom Tester', $role);
        app(StaffRepository::class)->save($staff);

        return (int) $staff->id();
    }

    // ---- the rule ----------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{string, bool}> */
    public static function numbers(): array
    {
        return [
            'a courier number' => ['1234567890', true],
            'letters, digits and hyphens' => ['AB-1234-cd', true],
            'the shortest' => ['AB12', true],
            'too short' => ['ABC', false],
            'the longest' => [str_repeat('A', 64), true],
            'one too long' => [str_repeat('A', 65), false],
            'a space' => ['AB 1234', false],
            'an underscore' => ['AB_1234', false],
            'a slash' => ['AB/1234', false],
            'cyrillic' => ['АБВГ1234', false],
            'a new line at the end' => ["AB1234\n", false],
            'a control character' => ["AB\x001234", false],
            'empty' => ['', false],
        ];
    }

    #[DataProvider('numbers')]
    public function test_the_one_rule(string $number, bool $valid): void
    {
        $this->assertSame($valid, TrackingNumber::isValid($number));
    }

    public function test_the_limit_is_the_narrowest_column_that_stores_a_number(): void
    {
        $widths = [];

        foreach (glob(dirname(__DIR__, 3).'/packages/EasyCo/*/database/migrations/*.php') ?: [] as $file) {
            if (preg_match_all('/->string\(\'tracking_number\'(?:,\s*(\d+))?\)/', (string) file_get_contents($file), $m) > 0) {
                foreach ($m[1] as $width) {
                    $widths[basename($file)][] = $width === '' ? 255 : (int) $width;
                }
            }
        }

        $this->assertCount(3, $widths, 'orders, shipments, shipment_parcels');
        $this->assertSame(TrackingNumber::MAX_LENGTH, min(array_merge(...array_values($widths))));
        $this->assertSame('/^[A-Za-z0-9-]{'.TrackingNumber::MIN_LENGTH.','.TrackingNumber::MAX_LENGTH.'}$/D', TrackingNumber::PATTERN);
    }

    public function test_a_courier_answer_is_held_to_it_where_it_is_built(): void
    {
        $this->expectException(InvalidCarrierDataException::class);

        new CreatedShipment('boxnow', 'ORD-1', 'REQ-1', str_repeat('9', 65));
    }

    public function test_a_label_is_held_to_it_too(): void
    {
        $this->expectException(InvalidCarrierDataException::class);

        new ShipmentLabel('boxnow', 'ORD-1', 'bad number!', 'https://example.test/label.pdf');
    }

    // ---- the recorder: the same rule for every source -----------------------------------------------------------------------------------

    #[DataProvider('numbers')]
    public function test_the_recorder_applies_it_to_every_source(string $number, bool $valid): void
    {
        $this->actingAsAdministrator();

        // The recorder trims typed input first (TrackingNumber::normalise()) and a blank value is "no number" (a clear, not a number), so the recorder
        // judges the normalised value; the rule itself (test_the_one_rule) judges the raw one.
        if (TrackingNumber::normalise($number) === null) {
            $this->assertSame('', trim($number));

            return;
        }

        $valid = TrackingNumber::isValid(TrackingNumber::normalise($number));

        foreach ([OrderTrackingRecorder::SOURCE_MANUAL, OrderTrackingRecorder::SOURCE_SHIPMENT_CREATED] as $source) {
            $orderId = $this->lockerOrderId();

            try {
                $this->recorder()->record($orderId, $number, $source, new DateTimeImmutable);
                $this->assertTrue($valid, $source.': refused as it should');
                $this->assertSame(trim($number), $this->numberOf($orderId));
            } catch (TrackingRecordRefusedException $e) {
                // a blank number is "clear", not a number: only a manual clear is a refusal of nothing; here an empty string is the only blank case
                $this->assertFalse($valid, $source.': refused');
                $this->assertSame(TrackingRecordRefusedException::NUMBER_INVALID, $e->reason);
                $this->assertNull($this->numberOf($orderId), 'nothing written');
            } catch (\InvalidArgumentException) {
                $this->assertSame('', $number, 'a created voucher with no number is a programming error, not a refusal');
            }
        }
    }

    // ---- the recorder checks the right itself -------------------------------------------------------------------------------------------

    public function test_with_no_acting_staff_member_the_recorder_refuses_every_source(): void
    {
        $orderId = $this->lockerOrderId();
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => 'KEEP-1234']);

        foreach ([[OrderTrackingRecorder::SOURCE_MANUAL, 'NEW-12345'], [OrderTrackingRecorder::SOURCE_SHIPMENT_CREATED, 'NEW-12345'], [OrderTrackingRecorder::SOURCE_SHIPMENT_CANCELLED, null]] as [$source, $number]) {
            try {
                $this->recorder()->record($orderId, $number, $source, new DateTimeImmutable);
                $this->fail($source.': a call with nobody acting must be refused');
            } catch (TrackingRecordRefusedException $e) {
                $this->assertSame(TrackingRecordRefusedException::NOT_PERMITTED, $e->reason);
            }
        }

        $this->assertSame('KEEP-1234', $this->numberOf($orderId));
        $this->assertSame(0, DB::table('order_events')->where('order_id', $orderId)->where('type', 'tracking_recorded')->count());
    }

    public function test_a_staff_member_without_order_manage_is_refused_whether_logged_in_or_passed_by_id(): void
    {
        $orderId = $this->lockerOrderId();
        $viewer = $this->staffId([Permission::ORDER_VIEW]);

        try {
            $this->recorder()->record($orderId, 'NEW-12345', OrderTrackingRecorder::SOURCE_SHIPMENT_CREATED, new DateTimeImmutable, null, $viewer);
            $this->fail('passed by id');
        } catch (TrackingRecordRefusedException $e) {
            $this->assertSame(TrackingRecordRefusedException::NOT_PERMITTED, $e->reason);
        }

        $this->actingAs(StaffPanelUser::find($viewer), 'staff');

        try {
            $this->recorder()->record($orderId, 'NEW-12345', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);
            $this->fail('logged in');
        } catch (TrackingRecordRefusedException $e) {
            $this->assertSame(TrackingRecordRefusedException::NOT_PERMITTED, $e->reason);
        }

        $this->assertNull($this->numberOf($orderId));
    }

    public function test_a_deactivated_staff_member_with_order_manage_is_refused_when_passed_by_id(): void
    {
        $orderId = $this->lockerOrderId();
        $id = $this->staffId([Permission::ORDER_MANAGE]);
        $staff = app(StaffRepository::class)->findById((string) $id);
        $staff->deactivate();
        app(StaffRepository::class)->save($staff);
        app()->forgetScopedInstances(); // the resolver keeps what it read for the rest of a request: read the stored state afresh

        foreach ([OrderTrackingRecorder::SOURCE_SHIPMENT_CREATED, OrderTrackingRecorder::SOURCE_MANUAL] as $source) {
            try {
                $this->recorder()->record($orderId, 'NEW-12345', $source, new DateTimeImmutable, null, $id);
                $this->fail($source.': a deactivated staff member recorded a number');
            } catch (TrackingRecordRefusedException $e) {
                $this->assertSame(TrackingRecordRefusedException::NOT_PERMITTED, $e->reason);
            }
        }

        $this->assertNull($this->numberOf($orderId), 'nothing written');
        $this->assertSame(0, DB::table('order_events')->where('order_id', $orderId)->where('type', 'tracking_recorded')->count());
    }

    public function test_a_system_source_carries_the_id_of_the_staff_member_who_started_it(): void
    {
        $orderId = $this->lockerOrderId();
        $manager = $this->staffId([Permission::ORDER_MANAGE]);

        $this->assertTrue($this->recorder()->record($orderId, 'NEW-12345', OrderTrackingRecorder::SOURCE_SHIPMENT_CREATED, new DateTimeImmutable, null, $manager), 'nobody is logged in: the id is the actor');
        $this->assertSame('NEW-12345', $this->numberOf($orderId));
    }

    // ---- a courier answers with a number that fails the rule ------------------------------------------------------------------------------

    private function create(string $orderId, int $staffId): ShipmentResult
    {
        return app(ShipmentService::class)->create($orderId, 'boxnow', '2', '2', self::SENDER, $staffId);
    }

    /** @param list<string> $parcelIds */
    private function answer(array $parcelIds): \Closure
    {
        return static fn (ShipmentRequest $request): ShipmentOutcome => ShipmentOutcome::ok(
            200,
            new CreatedShipment('boxnow', $request->idempotencyReference, 'REQ-1', '1234567890', $parcelIds),
            $parcelIds,
            null,
            ['reference' => $request->idempotencyReference],
            ['status' => 200, 'id' => 'REQ-1'],
        );
    }

    #[DataProvider('badParcelNumbers')]
    public function test_a_parcel_number_that_fails_the_rule_is_a_recorded_failure_not_an_exception_or_a_stuck_requesting(string $parcelId): void
    {
        $manager = $this->staffId([Permission::ORDER_MANAGE]);
        $orderId = $this->lockerOrderId();
        $this->gateway->answerCreate($this->answer([$parcelId]));

        $result = $this->create($orderId, $manager);

        $this->assertSame(ShipmentResult::FAILED, $result->kind);
        $this->assertSame('tracking_number_invalid', $result->code);
        $row = DB::table('shipments')->where('order_id', $orderId)->first();
        $this->assertSame('failed', $row->state, 'not requesting, not created');
        $this->assertSame('tracking_number_invalid', $row->error_code);
        $this->assertNull($this->numberOf($orderId), 'the order took no number');
        $this->assertNotSame((string) __('shipments.reason.generic'), VoucherMessages::reason($result->code, 'boxnow'), 'the person is told what happened, in words');
    }

    /** @return array<string, array{string}> */
    public static function badParcelNumbers(): array
    {
        return ['a space' => ['12 34'], 'too short' => ['12'], 'a script' => ['<b>1234</b>'], 'too long' => [str_repeat('7', 65)]];
    }

    // ---- VAL-2c: the answer must be for the courier that was asked ------------------------------------------------------------------------

    #[DataProvider('foreignCarrierCodes')]
    public function test_a_create_answer_for_another_courier_is_a_named_failure_and_nothing_is_live(string $answeredAs): void
    {
        $manager = $this->staffId([Permission::ORDER_MANAGE]);
        $orderId = $this->lockerOrderId();
        $this->gateway->answerCreate(static fn (ShipmentRequest $request): ShipmentOutcome => ShipmentOutcome::ok(
            200,
            new CreatedShipment($answeredAs, $request->idempotencyReference, 'REQ-1', '1234567890', ['1234567890']),
            ['1234567890'],
            null,
            ['reference' => $request->idempotencyReference],
            ['status' => 200, 'id' => 'REQ-1'],
        ));
        Log::spy();

        $result = $this->create($orderId, $manager);

        $this->assertSame(ShipmentResult::FAILED, $result->kind);
        $this->assertSame('carrier_code_mismatch', $result->code);
        $row = DB::table('shipments')->where('order_id', $orderId)->first();
        $this->assertSame(['failed', 'carrier_code_mismatch', null], [$row->state, $row->error_code, $row->external_id ?? null], 'recorded as failed, not created, no courier id kept as live');
        $this->assertNull($this->numberOf($orderId), 'the order took no number');
        $this->assertNull(app(ShipmentRepository::class)->findLiveByOrderId($orderId), 'nothing is live: the staff member may try again');
        $this->assertNotSame((string) __('shipments.reason.generic'), VoucherMessages::reason($result->code, 'boxnow'), 'the person is told what happened, in words');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Shipment create answer refused.' && $context['carrier'] === 'boxnow' && $context['reason'] === 'carrier_code_mismatch')->once();
    }

    /** @return array<string, array{string}> */
    public static function foreignCarrierCodes(): array
    {
        return ['another courier' => ['speedy'], 'the same in capitals' => ['BOXNOW'], 'a look-alike' => ['boxnow2']];
    }

    public function test_a_create_answer_for_the_courier_that_was_asked_is_still_created(): void
    {
        $manager = $this->staffId([Permission::ORDER_MANAGE]);
        $orderId = $this->lockerOrderId();
        $this->gateway->answerCreate($this->answer(['1234567890']));

        $this->assertSame(ShipmentResult::CREATED, $this->create($orderId, $manager)->kind);
    }

    public function test_a_lookup_that_finds_a_number_that_fails_the_rule_leaves_the_shipment_unknown(): void
    {
        $manager = $this->staffId([Permission::ORDER_MANAGE]);
        $orderId = $this->lockerOrderId();
        $this->gateway->answerCreate(ShipmentOutcome::unknown());
        $created = $this->create($orderId, $manager);
        $this->assertSame(ShipmentResult::UNKNOWN, $created->kind);
        $id = (string) $created->shipment->id();
        $this->gateway->answerFind(ShipmentOutcome::ok(200, null, ['bad number!'], null, [], ['status' => 200]));

        $result = app(ShipmentService::class)->resolveUnknown($id, $manager);

        $this->assertSame(ShipmentResult::STILL_UNKNOWN, $result->kind);
        $this->assertSame('tracking_number_invalid', $result->code);
        $this->assertSame('unknown', DB::table('shipments')->where('id', $id)->value('state'));
        $this->assertNull($this->numberOf($orderId));
    }

    public function test_a_good_number_still_goes_to_the_order_for_the_staff_member_who_clicked(): void
    {
        $manager = $this->staffId([Permission::ORDER_MANAGE]);
        $orderId = $this->lockerOrderId();
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $result = $this->create($orderId, $manager);

        $this->assertSame(ShipmentResult::CREATED, $result->kind);
        $this->assertTrue($result->trackingRecorded);
        $this->assertSame('1234567890', $this->numberOf($orderId));
    }

    public function test_the_voucher_is_created_but_the_order_takes_no_number_when_the_one_who_clicked_may_not_manage_orders(): void
    {
        $viewer = $this->staffId([Permission::ORDER_VIEW]);
        $orderId = $this->lockerOrderId();
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $result = $this->create($orderId, $viewer);

        $this->assertSame(ShipmentResult::CREATED, $result->kind, 'the voucher exists at the courier: it is never undone');
        $this->assertFalse($result->trackingRecorded);
        $this->assertNull($this->numberOf($orderId));
    }

    public function test_a_cancel_with_no_acting_staff_member_still_cancels_and_leaves_the_order_s_number_for_staff_to_correct(): void
    {
        $manager = $this->staffId([Permission::ORDER_MANAGE]);
        $orderId = $this->lockerOrderId();
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $created = $this->create($orderId, $manager);
        $this->assertSame('1234567890', $this->numberOf($orderId));
        Auth::guard('staff')->logout();
        $this->gateway->answerCancel(ShipmentOutcome::ok(200));

        $result = app(ShipmentService::class)->cancel((string) $created->shipment->id(), null);

        $this->assertSame(ShipmentResult::CANCELLED, $result->kind, 'the courier cancelled: the shipment is cancelled');
        $this->assertSame('1234567890', $this->numberOf($orderId), 'nobody acting: the number is not cleared');
    }
}
