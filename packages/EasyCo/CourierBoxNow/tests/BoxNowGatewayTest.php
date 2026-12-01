<?php

namespace EasyCo\CourierBoxNow\Tests;

use EasyCo\CourierBoxNow\BoxNowDeliveryRequest;
use EasyCo\CourierBoxNow\BoxNowGateway;
use EasyCo\CourierBoxNow\BoxNowMoney;
use EasyCo\Shipping\Carrier\CourierCredentials;
use EasyCo\Shipping\Carrier\CourierEnvironment;
use EasyCo\Shipping\Carrier\CourierResponse;
use EasyCo\Shipping\Carrier\OutcomeStatus;
use EasyCo\Shipping\Carrier\ParcelSpec;
use EasyCo\Shipping\Carrier\ShipmentOutcome;
use EasyCo\Shipping\Carrier\ShipmentRequest;
use EasyCo\Shipping\Contracts\CourierCache;
use EasyCo\Shipping\Contracts\TokenStore;
use EasyCo\Shipping\Exceptions\CourierHttpException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The BOX NOW voucher gateway (COUR-3a.3) against a fake CourierHttp: no network. Answers are shaped like the examples in BOX NOW's
 * API guide v1.65 (design §15.12). Every credential, name, phone and e-mail below is invented.
 */
final class BoxNowGatewayTest extends TestCase
{
    private const SECRET = 'fake-secret-for-tests-only';

    private const TOKEN = 'fake-access-token-for-tests-only';

    private const NAME = 'Ivan Petrov Test';

    private const PHONE = '+359 888 123 456';

    private const EMAIL = 'ivan.test@example.test';

    private FakeCourierHttp $http;

    private MemoryTokenStore $tokens;

    private MemoryCourierCache $cache;

    private BoxNowGateway $gateway;

    protected function setUp(): void
    {
        $this->http = new FakeCourierHttp;
        $this->tokens = new MemoryTokenStore;
        $this->cache = new MemoryCourierCache;
        $this->gateway = new BoxNowGateway($this->http, $this->tokens, $this->cache);
    }

    private function credentials(array $override = [], CourierEnvironment $environment = CourierEnvironment::TEST): CourierCredentials
    {
        return new CourierCredentials('boxnow', $environment, $override + [
            'api_host' => 'api-stage.boxnow.bg',
            'client_id' => 'fake-client-id',
            'client_secret' => self::SECRET,
        ]);
    }

    private function request(array $o = []): ShipmentRequest
    {
        return new ShipmentRequest(
            orderId: $o['orderId'] ?? '49',
            attempt: $o['attempt'] ?? 1,
            carrierCode: 'boxnow',
            serviceCode: 'locker',
            recipientName: self::NAME,
            recipientPhone: $o['phone'] ?? self::PHONE,
            countryCode: 'BG',
            settlement: 'Sofia',
            currency: $o['currency'] ?? 'EUR',
            goodsValueMinor: $o['goods'] ?? 2550,
            pickupPointReference: '5365',
            cashOnDeliveryMinor: array_key_exists('cod', $o) ? $o['cod'] : 2550,
            weightGrams: $o['weight'] ?? 1600,
            parcels: $o['parcels'] ?? [new ParcelSpec(1600, '2')],
            recipientEmail: self::EMAIL,
            originRef: '2',
            originContactName: 'Shop Test Ltd',
            originContactPhone: '+359 2 123 4567',
            originContactEmail: 'shop@example.test',
            options: $o['options'] ?? [],
        );
    }

    private function json(int $status, array $body): CourierResponse
    {
        return new CourierResponse($status, (string) json_encode($body));
    }

    private function tokenAnswer(int $expiresIn = 3600): CourierResponse
    {
        return $this->json(200, ['access_token' => self::TOKEN, 'token_type' => 'Bearer', 'expires_in' => $expiresIn]);
    }

    private function created(array $extra = []): CourierResponse
    {
        return $this->json(200, ['referenceNumber' => 'ref-77', 'parcels' => [['id' => '1234567890']]] + $extra);
    }

    /** the one create call after the token call */
    private function sentBody(int $index = 1): array
    {
        return $this->http->calls[$index]['body'];
    }

    private function allOutput(ShipmentOutcome $o): string
    {
        return (string) json_encode([$o->requestSnapshot, $o->responseSnapshot, $o->errorCode, $o->courierCode, $o->parcelIds]).print_r($o, true);
    }

    // ---- create: the §15.4 outcome table --------------------------------------------------------------------------------

    public function test_a_2xx_with_an_id_and_a_parcel_is_created(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->created());

        $o = $this->gateway->create($this->request(), $this->credentials());

        $this->assertSame(OutcomeStatus::OK, $o->status);
        $this->assertSame('ref-77', $o->shipment->externalId);
        $this->assertSame('1234567890', $o->shipment->trackingNumber);
        $this->assertSame(['1234567890'], $o->parcelIds);
        $this->assertSame('49-1', $o->shipment->idempotencyReference);

        [$auth, $create] = $this->http->calls;
        $this->assertSame('/api/v1/auth-sessions', $auth['path']);
        $this->assertSame('client_credentials', $auth['body']['grant_type']);
        $this->assertSame('/api/v1/delivery-requests', $create['path']);
        $this->assertSame('api-stage.boxnow.bg', $create['host']);
        $this->assertSame('Bearer '.self::TOKEN, $create['headers']['Authorization']);
        $this->assertFalse($create['call']->retryable, 'a create is a WRITE: never retried by the client');
        $this->assertTrue($auth['call']->retryable, 'a token request is a read');
    }

    public function test_the_request_id_may_be_named_id(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json(200, ['id' => 'ref-88', 'parcels' => [['id' => '9999999999'], ['id' => '9999999998']]]));

        $o = $this->gateway->create($this->request(), $this->credentials());

        $this->assertTrue($o->isOk());
        $this->assertSame('ref-88', $o->shipment->externalId);
        $this->assertSame(['9999999999', '9999999998'], $o->parcelIds);
    }

    #[DataProvider('badBodies')]
    public function test_a_2xx_with_an_unusable_body_is_unknown(string $body): void
    {
        $this->http->answer($this->tokenAnswer())->answer(new CourierResponse(200, $body));

        $o = $this->gateway->create($this->request(), $this->credentials());

        $this->assertSame(OutcomeStatus::UNKNOWN, $o->status);
        $this->assertSame('unknown_outcome', $o->errorCode);
        $this->assertCount(2, $this->http->calls, 'never a second create');
    }

    public static function badBodies(): array
    {
        return [
            'not json' => ['<html>ok</html>'],
            'no id' => ['{"parcels":[{"id":"1234567890"}]}'],
            'no parcels' => ['{"referenceNumber":"ref-1"}'],
            'empty parcels' => ['{"referenceNumber":"ref-1","parcels":[]}'],
            'parcel without id' => ['{"referenceNumber":"ref-1","parcels":[{"x":1}]}'],
            'unsafe id' => ['{"referenceNumber":"a b/c","parcels":[{"id":"1"}]}'],
        ];
    }

    #[DataProvider('unknownAnswers')]
    public function test_a_lost_or_ambiguous_answer_is_unknown_and_never_repeated(CourierResponse|CourierHttpException $answer): void
    {
        $this->http->answer($this->tokenAnswer())->answer($answer);

        $o = $this->gateway->create($this->request(), $this->credentials());

        $this->assertSame(OutcomeStatus::UNKNOWN, $o->status);
        $this->assertSame('unknown_outcome', $o->errorCode);
        $this->assertCount(2, $this->http->calls, 'a token and ONE create');
        $this->assertSame('49-1', $o->requestSnapshot['reference'], 'the snapshot of what was sent is kept');
    }

    public static function unknownAnswers(): array
    {
        return [
            '409' => [new CourierResponse(409, '{}')],
            '500' => [new CourierResponse(500, '')],
            '503' => [new CourierResponse(503, '{"message":"down"}')],
            'P410 duplicate orderNumber' => [new CourierResponse(400, '{"code":"P410","message":"duplicate"}')],
            'timeout' => [new CourierHttpException(CourierHttpException::TIMEOUT)],
            'connection' => [new CourierHttpException(CourierHttpException::CONNECTION)],
            'too large' => [new CourierHttpException(CourierHttpException::TOO_LARGE)],
            'redirect' => [new CourierHttpException(CourierHttpException::REDIRECT, 302)],
        ];
    }

    public function test_p410_keeps_the_courier_code_for_the_service(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json(400, ['code' => 'P410', 'message' => 'orderNumber exists']));

        $o = $this->gateway->create($this->request(), $this->credentials());

        $this->assertSame('p410', $o->courierCode);
        $this->assertSame(400, $o->httpStatus);
    }

    #[DataProvider('codeMap')]
    public function test_each_boxnow_code_maps_to_its_closed_code(int $status, string $code, string $closed): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json($status, ['code' => $code, 'message' => 'x']));

        $o = $this->gateway->create($this->request(), $this->credentials());

        $this->assertSame(OutcomeStatus::FAILED, $o->status);
        $this->assertSame($closed, $o->errorCode);
        $this->assertSame(strtolower($code), $o->courierCode);
        $this->assertCount(2, $this->http->calls);
    }

    public static function codeMap(): array
    {
        return [
            'P401' => [400, 'P401', 'invalid_origin'],
            'P402' => [400, 'P402', 'locker_unavailable'],
            'P405' => [400, 'P405', 'phone_invalid'],
            'C404' => [400, 'C404', 'phone_invalid'],
            'P406' => [400, 'P406', 'rejected'],
            'P421' => [400, 'P421', 'rejected'],
            'P408' => [400, 'P408', 'rejected'],
            'P400' => [400, 'P400', 'rejected'],
            'P411' => [400, 'P411', 'cod_not_allowed'],
            'P416' => [400, 'P416', 'cod_not_allowed'],
            'P440' => [400, 'P440', 'not_configured'],
            'P441' => [400, 'P441', 'not_configured'],
            'P466' => [403, 'P466', 'account_overdue'],
            'X403' => [403, 'X403', 'account_disabled'],
            'P414 (403, not your parcel)' => [403, 'P414', 'account_disabled'],
            'P461 (address field)' => [403, 'P461', 'rejected'],
            'P403 (unlisted P code)' => [400, 'P403', 'rejected'],
        ];
    }

    public function test_status_only_answers_map_by_status(): void
    {
        foreach ([[403, 'account_disabled'], [429, 'rate_limited'], [404, 'rejected'], [422, 'rejected'], [400, 'rejected']] as [$status, $closed]) {
            $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer(new CourierResponse($status, ''));
            $o = (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(), $this->credentials());

            $this->assertSame(OutcomeStatus::FAILED, $o->status, (string) $status);
            $this->assertSame($closed, $o->errorCode, (string) $status);
            $this->assertSame('http_'.$status, $o->courierCode);
        }
    }

    public function test_keywords_are_only_a_last_resort_and_never_beat_a_code(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json(400, ['message' => 'The destination locker is closed']));
        $this->assertSame('locker_unavailable', $this->gateway->create($this->request(), $this->credentials())->errorCode);

        $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer($this->json(400, ['code' => 'P400', 'message' => 'destination locker phone origin']));
        $o = (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(), $this->credentials());
        $this->assertSame('rejected', $o->errorCode, 'the structured code wins');

        $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer($this->json(503, ['message' => 'locker service down']));
        $o = (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(), $this->credentials());
        $this->assertSame(OutcomeStatus::UNKNOWN, $o->status, 'a keyword never turns an unknown into a failed');
    }

    public function test_the_error_code_may_sit_in_a_nested_error(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json(400, ['error' => ['code' => 'P402', 'message' => 'gone']]));

        $this->assertSame('locker_unavailable', $this->gateway->create($this->request(), $this->credentials())->errorCode);
    }

    // ---- token -------------------------------------------------------------------------------------------------------

    public function test_a_401_takes_one_fresh_token_and_sends_the_create_once_more(): void
    {
        $this->tokens->put($this->tokenKey(), 'stale-token', 3000);
        $this->http->answer(new CourierResponse(401, ''))->answer($this->tokenAnswer())->answer($this->created());

        $o = $this->gateway->create($this->request(), $this->credentials());

        $this->assertTrue($o->isOk());
        $this->assertSame(['/api/v1/delivery-requests', '/api/v1/auth-sessions', '/api/v1/delivery-requests'], array_column($this->http->calls, 'path'));
        $this->assertSame('Bearer stale-token', $this->http->calls[0]['headers']['Authorization']);
        $this->assertSame('Bearer '.self::TOKEN, $this->http->calls[2]['headers']['Authorization']);
    }

    public function test_a_401_after_the_refresh_is_auth_failed_and_not_sent_a_third_time(): void
    {
        $this->http->answer($this->tokenAnswer())->answer(new CourierResponse(401, ''))->answer($this->tokenAnswer())->answer(new CourierResponse(401, ''));

        $o = $this->gateway->create($this->request(), $this->credentials());

        $this->assertSame(OutcomeStatus::FAILED, $o->status);
        $this->assertSame('auth_failed', $o->errorCode);
        $this->assertCount(4, $this->http->calls);
    }

    public function test_the_token_is_cached_and_reused_for_expires_in_minus_60_seconds(): void
    {
        $this->http->answer($this->tokenAnswer(3600))->answer($this->created())->answer($this->created());

        $this->gateway->create($this->request(), $this->credentials());
        $this->gateway->create($this->request(['attempt' => 2]), $this->credentials());

        $this->assertSame(['/api/v1/auth-sessions', '/api/v1/delivery-requests', '/api/v1/delivery-requests'], array_column($this->http->calls, 'path'), 'one token for two creates');
        $this->assertSame(3540, $this->tokens->ttls[$this->tokenKey()]);
    }

    public function test_the_token_key_is_a_hash_of_client_id_and_environment_and_environments_do_not_share(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->created())->answer($this->tokenAnswer())->answer($this->created());

        $this->gateway->create($this->request(), $this->credentials());
        $this->gateway->create($this->request(), $this->credentials([], CourierEnvironment::PRODUCTION));

        $keys = array_keys($this->tokens->ttls);
        $this->assertCount(2, $keys);
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $key);
            $this->assertStringNotContainsString('fake-client-id', $key);
        }
    }

    public function test_a_token_that_cannot_be_had_means_nothing_was_sent(): void
    {
        foreach ([[400, 'auth_failed'], [401, 'auth_failed'], [403, 'account_disabled'], [429, 'rate_limited']] as [$status, $closed]) {
            $http = (new FakeCourierHttp)->answer(new CourierResponse($status, '{"error":"x"}'));
            $o = (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(), $this->credentials());

            $this->assertSame(OutcomeStatus::FAILED, $o->status, (string) $status);
            $this->assertSame($closed, $o->errorCode);
            $this->assertCount(1, $http->calls, 'no create was sent');
        }

        $http = (new FakeCourierHttp)->answer(new CourierHttpException(CourierHttpException::TIMEOUT));
        $o = (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(), $this->credentials());
        $this->assertSame(OutcomeStatus::FAILED, $o->status, 'a failed token request is safe to repeat');
        $this->assertCount(1, $http->calls);
    }

    public function test_the_partner_id_is_sent_as_a_header_only_when_set(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->created());
        $this->gateway->create($this->request(), $this->credentials(['partner_id' => '12345']));
        $this->assertSame('12345', $this->http->calls[1]['headers']['X-PartnerID']);

        $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer($this->created());
        (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(), $this->credentials());
        $this->assertArrayNotHasKey('X-PartnerID', $http->calls[1]['headers']);
    }

    // ---- local refusals: nothing is sent ----------------------------------------------------------------------------------

    public function test_missing_credentials_or_a_foreign_host_are_not_configured_and_send_nothing(): void
    {
        foreach ([['client_id' => ''], ['client_secret' => ''], ['api_host' => 'evil.example.com'], ['api_host' => '']] as $override) {
            $o = $this->gateway->create($this->request(), $this->credentials($override));
            $this->assertSame('not_configured', $o->errorCode);
        }

        $this->assertSame([], $this->http->calls);
    }

    public function test_a_cod_over_5000_is_refused_locally(): void
    {
        $o = $this->gateway->create($this->request(['cod' => 500001]), $this->credentials());
        $this->assertSame('rejected', $o->errorCode);
        $this->assertSame('cod_limit', $o->courierCode);
        $this->assertSame([], $this->http->calls);

        $this->http->answer($this->tokenAnswer())->answer($this->created());
        $this->assertTrue($this->gateway->create($this->request(['cod' => 500000]), $this->credentials())->isOk(), '5000.00 itself is allowed');
    }

    #[DataProvider('localRefusals')]
    public function test_other_local_refusals_send_nothing(array $override, string $closed): void
    {
        $o = $this->gateway->create($this->request($override), $this->credentials());

        $this->assertSame(OutcomeStatus::FAILED, $o->status);
        $this->assertSame($closed, $o->errorCode);
        $this->assertSame([], $this->http->calls);
    }

    public static function localRefusals(): array
    {
        return [
            'currency' => [['currency' => 'BGN'], 'currency_unsupported'],
            'phone without +' => [['phone' => '0888123456'], 'phone_invalid'],
            'phone garbage' => [['phone' => '+359 abc'], 'phone_invalid'],
            'no size' => [['parcels' => [new ParcelSpec(1000)]], 'rejected'],
            'size 4' => [['parcels' => [new ParcelSpec(1000, '4')]], 'rejected'],
            'cod with two parcels' => [['parcels' => [new ParcelSpec(1000, '1'), new ParcelSpec(1000, '1')]], 'rejected'],
        ];
    }

    public function test_an_address_delivery_is_refused_locally(): void
    {
        $request = new ShipmentRequest('49', 1, 'boxnow', 'locker', self::NAME, self::PHONE, 'BG', 'Sofia', 'EUR', 100, addressLine: 'Some street 1');

        $this->assertSame('locker_unavailable', $this->gateway->create($request, $this->credentials())->errorCode);
        $this->assertSame([], $this->http->calls);
    }

    // ---- the request body: money, weight, items ------------------------------------------------------------------------------

    public function test_a_cod_request_body(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->created());
        $this->gateway->create($this->request(), $this->credentials());

        $body = $this->sentBody();
        $this->assertSame('49-1', $body['orderNumber']);
        $this->assertSame('25.50', $body['invoiceValue']);
        $this->assertSame('cod', $body['paymentMode']);
        $this->assertSame('25.50', $body['amountToBeCollected']);
        $this->assertTrue($body['allowReturn'], 'COUR-3a.6: allowReturn is sent as true');
        $this->assertSame('2', $body['origin']['locationId']);
        $this->assertSame('5365', $body['destination']['locationId']);
        $this->assertSame('+359888123456', $body['destination']['contactNumber']);
        $this->assertSame(self::EMAIL, $body['destination']['contactEmail']);
        $this->assertSame(self::NAME, $body['destination']['contactName']);
        $this->assertCount(1, $body['items']);
        $this->assertSame(['id' => '49-1-1', 'name' => 'Order 49', 'value' => '25.50', 'weight' => 1.6, 'compartmentSize' => 2], $body['items'][0]);
        $this->assertArrayNotHasKey('notifyOnAccepted', $body);
    }

    public function test_a_prepaid_request_body_has_zero_money_and_one_item_per_parcel(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->created());
        $this->gateway->create($this->request(['cod' => null, 'parcels' => [new ParcelSpec(500, '1'), new ParcelSpec(0, '3')], 'options' => ['allow_return' => true]]), $this->credentials());

        $body = $this->sentBody();
        $this->assertSame('prepaid', $body['paymentMode']);
        $this->assertSame('0.00', $body['invoiceValue']);
        $this->assertSame('0.00', $body['amountToBeCollected']);
        $this->assertTrue($body['allowReturn'], 'true whatever a stray option says');
        $this->assertSame(['49-1-1', '49-1-2'], array_column($body['items'], 'id'));
        $this->assertSame(['12.75', '12.75'], array_column($body['items'], 'value'), 'a prepaid item carries the real goods value (2550 shared over two parcels), not 0.00');
        $this->assertSame([0.5, 1.0], array_column($body['items'], 'weight'), 'an unknown weight is the one fallback constant (1000 g = 1 kg)');
        $this->assertSame([1, 3], array_column($body['items'], 'compartmentSize'));
    }

    #[DataProvider('moneyCases')]
    public function test_money_is_an_integer_printed_without_floats(int $minor, string $expected): void
    {
        $this->assertSame($expected, BoxNowMoney::format($minor));
    }

    public static function moneyCases(): array
    {
        return [[0, '0.00'], [5, '0.05'], [1250, '12.50'], [500000, '5000.00'], [99, '0.99'], [100, '1.00'], [123456789, '1234567.89']];
    }

    public function test_a_negative_amount_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        BoxNowMoney::format(-1);
    }

    #[DataProvider('weights')]
    public function test_grams_become_kilograms(int $grams, float $kg): void
    {
        $this->assertSame($kg, BoxNowDeliveryRequest::kilograms($grams));
    }

    public static function weights(): array
    {
        return [[1600, 1.6], [250, 0.25], [1, 0.001], [1000, 1.0], [0, 1.0], [12345, 12.345]];
    }

    // ---- snapshots ----------------------------------------------------------------------------------------------------------

    public function test_snapshots_carry_no_name_phone_email_token_or_secret(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->created([
            'customer' => ['name' => self::NAME, 'email' => self::EMAIL, 'phoneNumber' => self::PHONE],
            'access_token' => self::TOKEN,
            'note' => 'free text with a secret '.self::SECRET,
        ]));

        $o = $this->gateway->create($this->request(), $this->credentials(['partner_id' => 'partner-xyz']));
        $all = $this->allOutput($o);

        foreach ([self::NAME, '888', self::EMAIL, 'example.test', self::TOKEN, self::SECRET, 'Bearer', 'partner-xyz', 'Shop Test'] as $needle) {
            $this->assertStringNotContainsString($needle, $all, $needle);
        }

        $this->assertSame('49-1', $o->requestSnapshot['reference']);
        $this->assertSame('5365', $o->requestSnapshot['destination_location_id']);
    }

    public function test_the_response_snapshot_is_a_whitelist_and_extra_fields_are_not_stored(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->created(['status' => 'x', 'trackingUrl' => 'https://x.test/t', 'extra' => ['a' => 1]]));

        $o = $this->gateway->create($this->request(), $this->credentials());

        $this->assertSame(['status' => 200, 'id' => 'ref-77', 'parcels' => [['id' => '1234567890']]], $o->responseSnapshot);
    }

    public function test_an_error_snapshot_keeps_only_the_code_and_the_field_names(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json(400, [
            'code' => 'P400',
            'message' => 'Bad data for '.self::NAME,
            'errors' => [['field' => 'destination.contactNumber', 'code' => 'P405', 'value' => self::PHONE], ['field' => 'bad field!']],
        ]));

        $o = $this->gateway->create($this->request(), $this->credentials());

        $this->assertSame(['status' => 400, 'error_code' => 'p400', 'error_fields' => ['destination.contactNumber']], $o->responseSnapshot);
        $this->assertStringNotContainsString(self::NAME, $this->allOutput($o));
        $this->assertStringNotContainsString('888', $this->allOutput($o));
    }

    public function test_no_secret_is_in_an_exception_or_the_outcome_when_the_client_fails(): void
    {
        $this->http->answer($this->tokenAnswer())->answer(new CourierHttpException(CourierHttpException::CONNECTION));

        $o = $this->gateway->create($this->request(), $this->credentials());

        $this->assertSame('connection_failed', $o->courierCode);
        $this->assertStringNotContainsString(self::SECRET, $this->allOutput($o));
        $this->assertStringNotContainsString(self::TOKEN, $this->allOutput($o));
    }

    // ---- lookup by our reference ---------------------------------------------------------------------------------------------

    public function test_find_by_reference_found(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json(200, ['data' => [
            ['id' => '1234567890', 'deliveryRequest' => ['orderNumber' => '49-1'], 'state' => 'new', 'customer' => ['name' => self::NAME]],
            ['id' => '1111111111', 'deliveryRequest' => ['orderNumber' => '49-10'], 'state' => 'new'],
            ['id' => '2222222222', 'orderNumber' => '49-11', 'state' => 'new'],
            ['id' => '3333333333', 'orderNumber' => '49-1', 'state' => 'in-transit'],
        ]]));

        $o = $this->gateway->findByReference('49-1', $this->credentials());

        $this->assertTrue($o->isOk());
        $this->assertSame(['1234567890', '3333333333'], $o->parcelIds, 'the number is read from deliveryRequest.orderNumber or the top level; parcels of another order number are ignored');
        $call = $this->http->calls[1];
        $this->assertSame('GET', $call['method']);
        $this->assertSame('/api/v1/parcels', $call['path']);
        $this->assertSame(['orderNumber' => '49-1'], $call['query']);
        $this->assertTrue($call['call']->retryable, 'a lookup is a read');
        $this->assertStringNotContainsString(self::NAME, $this->allOutput($o));
    }

    #[DataProvider('cancelledStates')]
    public function test_a_parcel_list_with_only_a_cancelled_parcel_means_none_found(string $state): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json(200, ['data' => [
            ['id' => '1234567890', 'deliveryRequest' => ['orderNumber' => '49-1'], 'state' => $state],
        ]]));

        $o = $this->gateway->findByReference('49-1', $this->credentials());

        $this->assertTrue($o->isOk());
        $this->assertSame([], $o->parcelIds);
        $this->assertSame(['status' => 200, 'parcels' => []], $o->responseSnapshot, 'ids only');
    }

    public static function cancelledStates(): array
    {
        return [['canceled'], ['cancelled'], ['canceled-return'], ['cancelled-return']];
    }

    public function test_a_live_parcel_beside_a_cancelled_one_is_still_found(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json(200, ['data' => [
            ['id' => '1111111111', 'deliveryRequest' => ['orderNumber' => '49-1'], 'state' => 'canceled'],
            ['id' => '2222222222', 'deliveryRequest' => ['orderNumber' => '49-1'], 'state' => 'in-final-destination'],
        ]]));

        $this->assertSame(['2222222222'], $this->gateway->findByReference('49-1', $this->credentials())->parcelIds);
    }

    // ---- the order-number prefix ------------------------------------------------------------------------------------------------

    public function test_the_prefix_is_put_before_the_reference_in_the_body_the_items_and_the_snapshot(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->created());

        $o = $this->gateway->create($this->request(['options' => ['order_number_prefix' => 'TEST']]), $this->credentials());

        $this->assertTrue($o->isOk());
        $body = $this->sentBody();
        $this->assertSame('TEST49-1', $body['orderNumber']);
        $this->assertSame('TEST49-1-1', $body['items'][0]['id']);
        $this->assertSame('TEST49-1', $o->requestSnapshot['order_number']);
        $this->assertSame('49-1', $o->requestSnapshot['reference'], 'our own reference is unchanged');
        $this->assertSame('49-1', $o->shipment->idempotencyReference);
    }

    public function test_an_empty_or_absent_prefix_changes_nothing(): void
    {
        foreach ([[], ['order_number_prefix' => ''], ['order_number_prefix' => null]] as $options) {
            $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer($this->created());
            (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(['options' => $options]), $this->credentials());

            $this->assertSame('49-1', $http->calls[1]['body']['orderNumber']);
        }
    }

    #[DataProvider('badPrefixes')]
    public function test_a_bad_prefix_is_refused_before_anything_is_sent(mixed $prefix): void
    {
        $o = $this->gateway->create($this->request(['options' => ['order_number_prefix' => $prefix]]), $this->credentials());

        $this->assertSame(OutcomeStatus::FAILED, $o->status);
        $this->assertSame('rejected', $o->errorCode);
        $this->assertSame('bad_prefix', $o->courierCode);
        $this->assertSame([], $this->http->calls);
    }

    public static function badPrefixes(): array
    {
        return [['ABCDEFGHI'], ['TE-ST'], ['TE ST'], ['TE/ST'], ['TE#ST'], ['ТЕСТ'], [42], [['A']]];
    }

    public function test_the_whole_number_must_stay_within_64_safe_characters(): void
    {
        // a request never has a reference over 42 characters, so the helper itself is checked with a long one
        foreach ([[str_repeat('9', 57), 'ABCDEFGH'], ['49 1', 'TEST'], ['49#1', '']] as [$reference, $prefix]) {
            try {
                BoxNowDeliveryRequest::orderNumber($reference, $prefix);
                $this->fail('must be refused');
            } catch (\EasyCo\CourierBoxNow\BoxNowLocalRefusal $e) {
                $this->assertSame('bad_reference', $e->courierCode);
            }
        }

        $this->assertSame('ABCDEFGH'.str_repeat('9', 56), BoxNowDeliveryRequest::orderNumber(str_repeat('9', 56), 'ABCDEFGH'), 'exactly 64 is allowed');
        $this->assertSame('49-1', BoxNowDeliveryRequest::orderNumber('49-1'));
    }

    public function test_the_prefixed_number_is_used_by_the_lookup_and_both_label_paths(): void
    {
        $this->http->answer($this->tokenAnswer())
            ->answer($this->json(200, ['data' => [
                ['id' => '1234567890', 'deliveryRequest' => ['orderNumber' => 'TEST49-1'], 'state' => 'new'],
                ['id' => '1111111111', 'deliveryRequest' => ['orderNumber' => '49-1'], 'state' => 'new'],
            ]]))
            ->answer(new CourierResponse(200, "%PDF-1.4\nfake"));

        $found = $this->gateway->findByReference('49-1', $this->credentials(), 'TEST');
        $this->assertSame(['orderNumber' => 'TEST49-1'], $this->http->calls[1]['query']);
        $this->assertSame(['1234567890'], $found->parcelIds, 'the comparison uses the prefixed number');

        $this->assertTrue($this->gateway->labelForReference('49-1', $this->credentials(), 'pdf', 'TEST')->isOk());
        $this->assertSame('/api/v1/delivery-requests/TEST49-1/label.pdf', $this->http->calls[2]['path']);

        $this->assertSame('bad_prefix', $this->gateway->findByReference('49-1', $this->credentials(), 'bad prefix')->courierCode);
        $this->assertSame('bad_prefix', $this->gateway->labelForReference('49-1', $this->credentials(), 'pdf', 'TE-ST')->courierCode);
        $this->assertCount(3, $this->http->calls, 'the refusals sent nothing');
    }

    // ---- P410 with the existing parcels; the id field ----------------------------------------------------------------------------

    public function test_a_p410_answer_keeps_its_parcel_ids_as_a_hint_and_stays_unknown(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json(400, ['code' => 'P410', 'message' => 'exists '.self::NAME, 'parcelIds' => ['1234567890', '1234567891']]));

        $o = $this->gateway->create($this->request(), $this->credentials());

        $this->assertSame(OutcomeStatus::UNKNOWN, $o->status);
        $this->assertSame(['status' => 400, 'parcel_ids' => ['1234567890', '1234567891'], 'error_code' => 'p410'], $o->responseSnapshot);
        $this->assertNull($o->shipment, 'never enough alone to resolve');
        $this->assertSame([], $o->parcelIds);
    }

    public function test_unsafe_parcel_ids_in_an_error_answer_are_dropped_whole(): void
    {
        foreach ([['1234567890', 'a b'], 'not a list', [['x']], array_fill(0, 11, '1234567890')] as $ids) {
            $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer($this->json(400, ['code' => 'P410', 'parcelIds' => $ids]));
            $o = (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(), $this->credentials());

            $this->assertArrayNotHasKey('parcel_ids', $o->responseSnapshot);
        }
    }

    public function test_when_both_id_fields_are_present_id_wins(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json(200, ['id' => 'req-1', 'referenceNumber' => 'req-2', 'parcels' => [['id' => '1234567890']]]));

        $this->assertSame('req-1', $this->gateway->create($this->request(), $this->credentials())->shipment->externalId);
    }

    public function test_a_prepaid_item_without_a_goods_value_is_zero_and_a_cod_item_is_the_collected_amount(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->created());
        $zero = new ShipmentRequest('49', 1, 'boxnow', 'locker', self::NAME, self::PHONE, 'BG', 'Sofia', 'EUR', 0, pickupPointReference: '5365', parcels: [new ParcelSpec(1000, '1')], recipientEmail: self::EMAIL, originRef: '2', originContactName: 'Shop', originContactPhone: '+359 2 123 4567', originContactEmail: 'shop@example.test');
        $this->gateway->create($zero, $this->credentials());
        $this->assertSame('0.00', $this->sentBody()['items'][0]['value']);

        $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer($this->created());
        (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(['cod' => 1510, 'goods' => 0]), $this->credentials());
        $this->assertSame(['15.10', '15.10'], [$http->calls[1]['body']['invoiceValue'], $http->calls[1]['body']['items'][0]['value']], 'COD with no goods value: the old rule, the collected amount');
    }

    public function test_the_item_value_is_the_goods_value_before_the_order_discount_while_the_money_fields_stay_what_the_customer_pays(): void
    {
        // the real shop: items 50.00, promo -5.00, delivery 0.00, total 45.00 -> item 50.00, invoiceValue and amountToBeCollected 45.00
        $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer($this->created());
        (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(['goods' => 5000, 'cod' => 4500]), $this->credentials());
        $body = $http->calls[1]['body'];
        $this->assertSame(['45.00', '45.00', 'cod', '50.00'], [$body['invoiceValue'], $body['amountToBeCollected'], $body['paymentMode'], $body['items'][0]['value']]);

        // prepaid: the same item value, the money fields 0.00
        $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer($this->created());
        (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(['goods' => 5000, 'cod' => null]), $this->credentials());
        $body = $http->calls[1]['body'];
        $this->assertSame(['0.00', '0.00', 'prepaid', '50.00'], [$body['invoiceValue'], $body['amountToBeCollected'], $body['paymentMode'], $body['items'][0]['value']]);
    }

    public function test_an_odd_goods_value_is_shared_over_parcels_without_losing_a_cent(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->created());
        $request = new ShipmentRequest('49', 1, 'boxnow', 'locker', self::NAME, self::PHONE, 'BG', 'Sofia', 'EUR', 1001, pickupPointReference: '5365', parcels: [new ParcelSpec(1000, '1'), new ParcelSpec(1000, '2'), new ParcelSpec(1000, '3')], recipientEmail: self::EMAIL, originRef: '2', originContactName: 'Shop', originContactPhone: '+359 2 123 4567', originContactEmail: 'shop@example.test');
        $this->gateway->create($request, $this->credentials());

        $values = array_column($this->sentBody()['items'], 'value');
        $this->assertSame(['3.34', '3.34', '3.33'], $values);
        $this->assertSame('0.00', $this->sentBody()['invoiceValue'], 'invoiceValue and amountToBeCollected stay 0.00 when prepaid');
    }

    public function test_a_contact_longer_than_255_characters_is_refused_locally(): void
    {
        $request = new ShipmentRequest('49', 1, 'boxnow', 'locker', self::NAME, self::PHONE, 'BG', 'Sofia', 'EUR', 100, pickupPointReference: '5365', parcels: [new ParcelSpec(1000, '1')], recipientEmail: self::EMAIL, originRef: '2', originContactName: str_repeat('A', 256), originContactPhone: '+359 2 123 4567', originContactEmail: 'shop@example.test');

        $this->assertSame('field_too_long', $this->gateway->create($request, $this->credentials())->courierCode);
        $this->assertSame([], $this->http->calls);
    }

    public function test_find_by_reference_empty(): void
    {
        foreach (['{"data":[]}', '[]'] as $body) {
            $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer(new CourierResponse(200, $body));
            $o = (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->findByReference('49-1', $this->credentials());

            $this->assertTrue($o->isOk());
            $this->assertSame([], $o->parcelIds);
        }
    }

    public function test_find_by_reference_failures(): void
    {
        $this->http->answer($this->tokenAnswer())->answer(new CourierResponse(200, 'garbage'));
        $this->assertSame(OutcomeStatus::UNKNOWN, $this->gateway->findByReference('49-1', $this->credentials())->status);

        $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer(new CourierHttpException(CourierHttpException::TIMEOUT));
        $this->assertSame(OutcomeStatus::UNKNOWN, (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->findByReference('49-1', $this->credentials())->status);

        $this->assertSame('rejected', $this->gateway->findByReference('49#1', $this->credentials())->errorCode, 'an unsafe reference is refused before sending');
    }

    // ---- cancel --------------------------------------------------------------------------------------------------------------

    public function test_cancel_ok_and_repeat(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json(200, ['id' => '1234567890', 'state' => 'cancelled']))->answer($this->json(200, []));

        $first = $this->gateway->cancel('1234567890', $this->credentials());
        $again = $this->gateway->cancel('1234567890', $this->credentials());

        $this->assertTrue($first->isOk());
        $this->assertTrue($again->isOk(), 'cancelling a cancelled parcel has no effect and is a success');
        $call = $this->http->calls[1];
        $this->assertSame('POST', $call['method']);
        $this->assertSame('/api/v1/parcels/1234567890:cancel', $call['path']);
        $this->assertFalse($call['call']->retryable, 'a cancel is a write');
        $this->assertCount(3, $this->http->calls, 'the token is reused');
    }

    public function test_cancel_p420_404_and_timeout(): void
    {
        $this->http->answer($this->tokenAnswer())
            ->answer($this->json(400, ['code' => 'P420', 'message' => 'cannot cancel']))
            ->answer(new CourierResponse(404, ''))
            ->answer(new CourierHttpException(CourierHttpException::TIMEOUT));

        $p420 = $this->gateway->cancel('1234567890', $this->credentials());
        $this->assertSame(OutcomeStatus::FAILED, $p420->status);
        $this->assertSame('cannot_cancel', $p420->errorCode);

        $notFound = $this->gateway->cancel('1234567890', $this->credentials());
        $this->assertSame(OutcomeStatus::FAILED, $notFound->status);
        $this->assertSame('rejected', $notFound->errorCode);
        $this->assertSame('http_404', $notFound->courierCode);

        $timeout = $this->gateway->cancel('1234567890', $this->credentials());
        $this->assertSame(OutcomeStatus::UNKNOWN, $timeout->status, 'the cancel may have happened: the service keeps cancel_requested');
    }

    public function test_cancel_refuses_an_unsafe_id_before_sending(): void
    {
        $this->assertSame('rejected', $this->gateway->cancel('12/../3', $this->credentials())->errorCode);
        $this->assertSame([], $this->http->calls);
    }

    // ---- labels ---------------------------------------------------------------------------------------------------------------

    public function test_a_pdf_label_per_parcel(): void
    {
        $this->http->answer($this->tokenAnswer())->answer(new CourierResponse(200, "%PDF-1.4\nfake"));

        $o = $this->gateway->label('1234567890', $this->credentials());

        $this->assertTrue($o->isOk());
        $this->assertStringStartsWith('%PDF', $o->label->pdf);
        $call = $this->http->calls[1];
        $this->assertSame('/api/v1/parcels/1234567890/label.pdf', $call['path']);
        $this->assertSame('application/pdf', $call['headers']['Accept']);
        $this->assertTrue($call['call']->retryable);
        $this->assertSame([[], []], [$o->requestSnapshot, $o->responseSnapshot], 'a label is never in a snapshot');
    }

    public function test_a_pdf_label_per_request_uses_our_reference(): void
    {
        $this->http->answer($this->tokenAnswer())->answer(new CourierResponse(200, "%PDF-1.4\nfake"));

        $o = $this->gateway->labelForReference('49-1', $this->credentials());

        $this->assertTrue($o->isOk());
        $this->assertSame('/api/v1/delivery-requests/49-1/label.pdf', $this->http->calls[1]['path']);
    }

    public function test_a_zpl_label(): void
    {
        $this->http->answer($this->tokenAnswer())->answer(new CourierResponse(200, '^XA^FO10,10^FDfake^FS^XZ'));

        $o = $this->gateway->label('1234567890', $this->credentials(), 'zpl');

        $this->assertTrue($o->isOk());
        $this->assertSame('/api/v1/parcels/1234567890/label.zpl', $this->http->calls[1]['path']);
    }

    public function test_label_failures_are_label_unavailable(): void
    {
        $answers = [new CourierResponse(404, ''), new CourierResponse(500, ''), new CourierResponse(200, 'not a pdf'), new CourierResponse(200, ''), new CourierHttpException(CourierHttpException::TOO_LARGE)];

        foreach ($answers as $answer) {
            $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer($answer);
            $o = (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->label('1234567890', $this->credentials());

            $this->assertSame(OutcomeStatus::FAILED, $o->status);
            $this->assertSame('label_unavailable', $o->errorCode);
        }

        $this->assertSame('rejected', $this->gateway->label('a b', $this->credentials())->errorCode);
        $this->assertSame('rejected', $this->gateway->label('1234567890', $this->credentials(), 'png')->errorCode);
        $this->assertSame('rejected', $this->gateway->labelForReference('49#1', $this->credentials())->errorCode);
    }

    // ---- origins ---------------------------------------------------------------------------------------------------------------

    public function test_origins_are_read_and_cached_for_an_hour(): void
    {
        $this->http->answer($this->tokenAnswer())->answer($this->json(200, ['data' => [
            ['id' => '2', 'name' => 'Main warehouse', 'addressLine1' => 'Some street 1', 'locationType' => 'warehouse', 'contactEmail' => 'x@example.test'],
            ['name' => 'no id'],
        ]]));

        $first = $this->gateway->origins($this->credentials());
        $second = $this->gateway->origins($this->credentials());

        $this->assertCount(1, $first);
        $this->assertSame('2', $first[0]->id);
        $this->assertSame('Main warehouse', $first[0]->name);
        $this->assertSame('warehouse', $first[0]->locationType);
        $this->assertEquals($first, $second);
        $this->assertCount(2, $this->http->calls, 'the second read came from the cache');
        $this->assertSame('/api/v1/origins', $this->http->calls[1]['path']);
        $this->assertSame(3600, array_values($this->cache->ttls)[0]);
        $this->assertStringNotContainsString('example.test', (string) array_values($this->cache->store)[0], 'only id, name, address and type are cached');
    }

    public function test_origins_failures_throw_a_closed_code(): void
    {
        $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer(new CourierResponse(500, ''));

        try {
            (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->origins($this->credentials());
            $this->fail('must throw');
        } catch (CourierHttpException $e) {
            $this->assertSame('courier_unavailable', $e->closedCode);
        }

        $http = (new FakeCourierHttp)->answer(new CourierResponse(401, ''));

        try {
            (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->origins($this->credentials());
            $this->fail('must throw');
        } catch (CourierHttpException $e) {
            $this->assertSame('auth_failed', $e->closedCode);
        }
    }

    // ---- COUR-3a.4 corrections ----------------------------------------------------------------------------------------------------

    public function test_an_unmapped_pxxx_code_is_rejected_and_the_text_is_never_read(): void
    {
        foreach (['P499', 'P403', 'P424'] as $code) {
            $http = (new FakeCourierHttp)->answer($this->tokenAnswer())->answer($this->json(400, ['code' => $code, 'message' => 'bad destination locker, wrong phone, origin warehouse']));
            $o = (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(), $this->credentials());

            $this->assertSame(OutcomeStatus::FAILED, $o->status, $code);
            $this->assertSame('rejected', $o->errorCode, $code.': no keyword fallback behind a structured code');
            $this->assertSame(strtolower($code), $o->courierCode);
        }

        $this->assertNull(\EasyCo\CourierBoxNow\BoxNowErrors::byCode('P499'));
    }

    public function test_an_unmapped_pxxx_code_keeps_the_http_status_rule(): void
    {
        foreach ([[403, 'account_disabled'], [429, 'rate_limited'], [401, 'auth_failed']] as [$status, $closed]) {
            $this->assertSame($closed, \EasyCo\CourierBoxNow\BoxNowErrors::classify($status, ['code' => 'P499', 'message' => 'locker'], false), (string) $status);
        }

        $this->assertSame('unknown_outcome', \EasyCo\CourierBoxNow\BoxNowErrors::classify(503, ['code' => 'P499', 'message' => 'locker'], true));
        $this->assertSame('unknown_outcome', \EasyCo\CourierBoxNow\BoxNowErrors::classify(409, ['code' => 'P499'], true));
    }

    public function test_keywords_still_work_for_an_answer_with_no_structured_code(): void
    {
        $this->assertSame('locker_unavailable', \EasyCo\CourierBoxNow\BoxNowErrors::classify(400, ['message' => 'destination locker closed'], true));
        $this->assertSame('invalid_origin', \EasyCo\CourierBoxNow\BoxNowErrors::classify(400, ['error' => ['message' => 'bad warehouse']], true));
        $this->assertSame('rejected', \EasyCo\CourierBoxNow\BoxNowErrors::classify(400, ['message' => 'nothing known'], true));
    }

    #[DataProvider('tokenDown')]
    public function test_a_token_call_that_cannot_reach_the_courier_is_courier_unavailable_and_nothing_is_sent(CourierResponse|CourierHttpException $answer): void
    {
        $http = (new FakeCourierHttp)->answer($answer);
        $o = (new BoxNowGateway($http, new MemoryTokenStore, $this->cache))->create($this->request(), $this->credentials());

        $this->assertSame(OutcomeStatus::FAILED, $o->status, 'nothing was sent: safe to repeat');
        $this->assertSame('courier_unavailable', $o->errorCode);
        $this->assertCount(1, $http->calls, 'no create was sent');
    }

    public static function tokenDown(): array
    {
        return [
            '500' => [new CourierResponse(500, '')],
            '503' => [new CourierResponse(503, '{"message":"down"}')],
            'timeout' => [new CourierHttpException(CourierHttpException::TIMEOUT)],
            'connection' => [new CourierHttpException(CourierHttpException::CONNECTION)],
            'too large' => [new CourierHttpException(CourierHttpException::TOO_LARGE)],
            '200 without a token' => [new CourierResponse(200, '{"nothing":1}')],
        ];
    }

    public function test_a_create_timeout_after_a_good_token_is_still_unknown(): void
    {
        $this->http->answer($this->tokenAnswer())->answer(new CourierHttpException(CourierHttpException::TIMEOUT));

        $this->assertSame(OutcomeStatus::UNKNOWN, $this->gateway->create($this->request(), $this->credentials())->status);
    }

    private function tokenKey(): string
    {
        return hash('sha256', 'boxnow|test|fake-client-id');
    }
}

final class MemoryTokenStore implements TokenStore
{
    /** @var array<string, string> */
    public array $store = [];

    /** @var array<string, int> */
    public array $ttls = [];

    public function get(string $key): ?string
    {
        return $this->store[$key] ?? null;
    }

    public function put(string $key, string $token, int $ttlSeconds): void
    {
        $this->store[$key] = $token;
        $this->ttls[$key] = $ttlSeconds;
    }

    public function forget(string $key): void
    {
        unset($this->store[$key]);
    }
}

final class MemoryCourierCache implements CourierCache
{
    /** @var array<string, string> */
    public array $store = [];

    /** @var array<string, int> */
    public array $ttls = [];

    public function get(string $key): ?string
    {
        return $this->store[$key] ?? null;
    }

    public function put(string $key, string $value, int $ttlSeconds): void
    {
        $this->store[$key] = $value;
        $this->ttls[$key] = $ttlSeconds;
    }
}
