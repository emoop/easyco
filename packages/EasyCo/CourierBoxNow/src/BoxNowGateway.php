<?php

namespace EasyCo\CourierBoxNow;

use Closure;
use EasyCo\Shipping\Carrier\CallKind;
use EasyCo\Shipping\Carrier\CourierCredentials;
use EasyCo\Shipping\Carrier\CourierRedactor;
use EasyCo\Shipping\Carrier\CourierResponse;
use EasyCo\Shipping\Carrier\CreatedShipment;
use EasyCo\Shipping\Carrier\HttpCall;
use EasyCo\Shipping\Carrier\LabelDocument;
use EasyCo\Shipping\Carrier\ShipmentError;
use EasyCo\Shipping\Carrier\ShipmentOutcome;
use EasyCo\Shipping\Carrier\ShipmentRequest;
use EasyCo\Shipping\Contracts\CourierCache;
use EasyCo\Shipping\Contracts\CourierHttp;
use EasyCo\Shipping\Contracts\ShipmentVoucherGateway;
use EasyCo\Shipping\Contracts\TokenStore;
use EasyCo\Shipping\Exceptions\CourierHttpException;
use EasyCo\Shipping\Exceptions\InvalidCarrierDataException;

/**
 * BOX NOW's voucher API (courier-integration-design.md §15.3-§15.8). NO service, NO UI: every call returns a CLOSED ShipmentOutcome
 * (or, for the warehouse list, a list / a CourierHttpException) and the shipments service of COUR-3a.4 decides the state from it.
 *
 *  - ONE way to the network: the allowlisted CourierHttp. No credential, token, header, URL or body is in an outcome, a snapshot or an exception.
 *  - TOKEN: `POST /api/v1/auth-sessions` (a read), kept in the TokenStore for expires_in - 60 s, under a key hashed from the client id and
 *    the environment. A 401 on a call forgets it, takes ONE fresh token and sends the call ONCE more (a 401 proves nothing was processed).
 *  - create / cancel are WRITES: never retried by the client, never repeated here except that one 401 resend.
 *  - Reads (find, labels, origins) may be retried by the client.
 *  - A lost answer to a create (timeout, 5xx, 409, P410, a body we cannot read) is `unknown`, never `failed`.
 *
 * The create answer is `{"id": ..., "parcels": [{"id": ...}]}` (OpenAPI v1.72); `referenceNumber` is still accepted for the request id.
 * VERIFY on the Sandbox (§15.12): the weight fallback, the origins answer shape, the currency list.
 */
final class BoxNowGateway implements ShipmentVoucherGateway
{
    public const ORIGINS_TTL_SECONDS = 3600;

    /** The token is dropped this long before BOX NOW's own expiry. */
    private const TOKEN_MARGIN_SECONDS = 60;

    /** Parcel states that mean "no longer a live voucher", both spellings. */
    private const CANCELLED_STATES = ['canceled', 'cancelled', 'canceled-return', 'cancelled-return'];

    public function __construct(
        private readonly CourierHttp $http,
        private readonly TokenStore $tokens,
        private readonly CourierCache $cache,
    ) {}

    /** One delivery request with one item per parcel. A WRITE: sent once. */
    public function create(ShipmentRequest $request, CourierCredentials $credentials): ShipmentOutcome
    {
        $conn = $this->connection($credentials);

        if ($conn === null) {
            return ShipmentOutcome::failed(ShipmentError::NOT_CONFIGURED);
        }

        try {
            $built = BoxNowDeliveryRequest::build($request);
        } catch (BoxNowLocalRefusal $e) {
            return ShipmentOutcome::failed($e->closedCode, $e->courierCode);
        }

        $snapshot = $built['snapshot'];
        $call = HttpCall::write(BoxNowDescriptor::CODE, 'create_delivery_request', CallKind::ADMIN);

        try {
            $response = $this->authorized($conn, fn (array $headers) => $this->http->postJson($conn['host'], '/api/v1/delivery-requests', $built['body'], $call, $headers));
        } catch (CourierHttpException $e) {
            return $this->transportFailure($e, $snapshot);
        }

        if ($response instanceof ShipmentOutcome) {
            // The token could not be had: nothing was sent.
            return $this->withRequestSnapshot($response, $snapshot);
        }

        $json = $response->json();

        if (! $response->successful()) {
            return $this->failure($response, $json, true, $snapshot);
        }

        $requestId = self::safeId($json['id'] ?? $json['referenceNumber'] ?? null);
        $parcelIds = self::parcelIds($json['parcels'] ?? null);
        $responseSnapshot = $this->responseSnapshot($response->status, $json);

        if ($requestId === null || $parcelIds === null || $parcelIds === []) {
            return ShipmentOutcome::unknown('bad_body', $response->status, $snapshot, $responseSnapshot);
        }

        try {
            $created = new CreatedShipment(BoxNowDescriptor::CODE, $request->idempotencyReference, $requestId, $parcelIds[0], $parcelIds);
        } catch (InvalidCarrierDataException) {
            return ShipmentOutcome::unknown('bad_body', $response->status, $snapshot, $responseSnapshot);
        }

        return ShipmentOutcome::ok($response->status, $created, $parcelIds, null, $snapshot, $responseSnapshot);
    }

    /**
     * A READ by OUR order number (`GET /api/v1/parcels?orderNumber=`): the parcels BOX NOW holds for a reference, e.g. to resolve an
     * `unknown` create (§15.4). `ok` with an empty `parcelIds` = BOX NOW has none.
     */
    public function findByReference(string $reference, CourierCredentials $credentials, ?string $prefix = null): ShipmentOutcome
    {
        $conn = $this->connection($credentials);

        if ($conn === null) {
            return ShipmentOutcome::failed(ShipmentError::NOT_CONFIGURED);
        }

        try {
            $reference = BoxNowDeliveryRequest::orderNumber($reference, $prefix);
        } catch (BoxNowLocalRefusal $e) {
            return ShipmentOutcome::failed($e->closedCode, $e->courierCode);
        }

        $call = HttpCall::read(BoxNowDescriptor::CODE, 'find_parcels', CallKind::ADMIN);

        try {
            $response = $this->authorized($conn, fn (array $headers) => $this->http->get($conn['host'], '/api/v1/parcels', ['orderNumber' => $reference], $call, $headers));
        } catch (CourierHttpException $e) {
            return $this->transportFailure($e);
        }

        if ($response instanceof ShipmentOutcome) {
            return $response;
        }

        $json = $response->json();

        if (! $response->successful()) {
            return $this->failure($response, $json, false);
        }

        $items = is_array($json) ? ($json['data'] ?? $json['parcels'] ?? (array_is_list($json) ? $json : null)) : null;

        if (! is_array($items) || ($items !== [] && ! array_is_list($items))) {
            return ShipmentOutcome::unknown('bad_body', $response->status);
        }

        $ids = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            // The lookup is by our (prefixed) order number: a parcel that names another one is not ours. v1.72 puts it in `deliveryRequest.orderNumber`.
            $named = is_array($item['deliveryRequest'] ?? null) && isset($item['deliveryRequest']['orderNumber']) ? $item['deliveryRequest']['orderNumber'] : ($item['orderNumber'] ?? null);

            if ($named !== null && $named !== $reference) {
                continue;
            }

            // A cancelled parcel is not a voucher that exists any more (v1.72 spells it `canceled`, the older guide `cancelled`).
            if (in_array($item['state'] ?? null, self::CANCELLED_STATES, true)) {
                continue;
            }

            $id = self::safeId($item['id'] ?? null);

            if ($id !== null) {
                $ids[] = $id;
            }
        }

        $ids = array_values(array_unique($ids));

        return ShipmentOutcome::ok($response->status, null, $ids, null, [], ['status' => $response->status, 'parcels' => array_map(static fn (string $id): array => ['id' => $id], $ids)]);
    }

    /** Cancels ONE parcel (`POST /api/v1/parcels/{id}:cancel`). A WRITE; cancelling a cancelled parcel is a no-op at BOX NOW, so repeating it is safe. */
    public function cancel(string $parcelId, CourierCredentials $credentials): ShipmentOutcome
    {
        $conn = $this->connection($credentials);

        if ($conn === null) {
            return ShipmentOutcome::failed(ShipmentError::NOT_CONFIGURED);
        }

        if (preg_match(BoxNowDeliveryRequest::SAFE_ID, $parcelId) !== 1) {
            return ShipmentOutcome::failed(ShipmentError::REJECTED, 'bad_id');
        }

        $call = HttpCall::write(BoxNowDescriptor::CODE, 'cancel_parcel', CallKind::ADMIN);

        try {
            $response = $this->authorized($conn, fn (array $headers) => $this->http->postJson($conn['host'], '/api/v1/parcels/'.$parcelId.':cancel', [], $call, $headers));
        } catch (CourierHttpException $e) {
            return $this->transportFailure($e);
        }

        if ($response instanceof ShipmentOutcome) {
            return $response;
        }

        if (! $response->successful()) {
            return $this->failure($response, $response->json(), false);
        }

        return ShipmentOutcome::ok($response->status, null, [$parcelId], null, [], ['status' => $response->status]);
    }

    /** The label of ONE parcel: `GET /api/v1/parcels/{id}/label.pdf` (or `.zpl`). A READ; the bytes are in the outcome's `label`. */
    public function label(string $parcelId, CourierCredentials $credentials, string $format = 'pdf'): ShipmentOutcome
    {
        if (preg_match(BoxNowDeliveryRequest::SAFE_ID, $parcelId) !== 1) {
            return ShipmentOutcome::failed(ShipmentError::REJECTED, 'bad_id');
        }

        return $this->fetchLabel('/api/v1/parcels/'.$parcelId.'/label.', $format, $credentials, 'label_parcel');
    }

    /** The labels of ALL parcels of one delivery request, by OUR reference: `GET /api/v1/delivery-requests/{orderNumber}/label.pdf`. */
    public function labelForReference(string $reference, CourierCredentials $credentials, string $format = 'pdf', ?string $prefix = null): ShipmentOutcome
    {
        try {
            $reference = BoxNowDeliveryRequest::orderNumber($reference, $prefix);
        } catch (BoxNowLocalRefusal $e) {
            return ShipmentOutcome::failed($e->closedCode, $e->courierCode);
        }

        return $this->fetchLabel('/api/v1/delivery-requests/'.$reference.'/label.', $format, $credentials, 'label_request');
    }

    /**
     * The sender's warehouses / origins (`GET /api/v1/origins`), cached for an hour. NOT secret.
     *
     * @return list<BoxNowOrigin>
     *
     * @throws CourierHttpException closed code only
     */
    public function origins(CourierCredentials $credentials): array
    {
        $conn = $this->connection($credentials);

        if ($conn === null) {
            throw new CourierHttpException(CourierHttpException::NOT_CONFIGURED);
        }

        $cacheKey = 'boxnow.origins.'.$conn['key'];
        $cached = $this->cache->get($cacheKey);
        $decoded = $cached === null ? null : json_decode($cached, true);

        if (is_array($decoded)) {
            return array_values(array_filter(array_map(static fn ($row): ?BoxNowOrigin => is_array($row) && isset($row['id'], $row['name']) ? new BoxNowOrigin((string) $row['id'], (string) $row['name'], $row['address'] ?? null, $row['type'] ?? null) : null, $decoded)));
        }

        $call = HttpCall::read(BoxNowDescriptor::CODE, 'origins', CallKind::ADMIN);
        $response = $this->authorized($conn, fn (array $headers) => $this->http->get($conn['host'], '/api/v1/origins', [], $call, $headers));

        if ($response instanceof ShipmentOutcome) {
            throw new CourierHttpException($response->errorCode === ShipmentError::AUTH_FAILED ? CourierHttpException::AUTH_FAILED : ($response->errorCode === ShipmentError::NOT_CONFIGURED ? CourierHttpException::NOT_CONFIGURED : CourierHttpException::UNAVAILABLE));
        }

        if (! $response->successful()) {
            throw new CourierHttpException($response->status === 401 ? CourierHttpException::AUTH_FAILED : CourierHttpException::UNAVAILABLE, $response->status);
        }

        $json = $response->json();
        $items = is_array($json) ? ($json['data'] ?? $json['origins'] ?? (array_is_list($json) ? $json : null)) : null;

        if (! is_array($items) || ($items !== [] && ! array_is_list($items))) {
            throw new CourierHttpException(CourierHttpException::INVALID_RESPONSE, $response->status);
        }

        $origins = [];

        foreach ($items as $item) {
            $id = is_array($item) ? self::safeId($item['id'] ?? null) : null;
            $name = is_array($item) ? self::text($item['name'] ?? $item['title'] ?? null) : null;

            if ($id === null || $name === null) {
                continue;
            }

            $origins[] = new BoxNowOrigin($id, $name, self::text($item['addressLine1'] ?? null), self::text($item['locationType'] ?? $item['type'] ?? null));
        }

        $this->cache->put($cacheKey, (string) json_encode(array_map(static fn (BoxNowOrigin $o): array => ['id' => $o->id, 'name' => $o->name, 'address' => $o->addressLine, 'type' => $o->locationType], $origins)), self::ORIGINS_TTL_SECONDS);

        return $origins;
    }

    // ---- internals ---------------------------------------------------------------------------------------------------

    private function fetchLabel(string $pathPrefix, string $format, CourierCredentials $credentials, string $operation): ShipmentOutcome
    {
        if (! in_array($format, ['pdf', 'zpl'], true)) {
            return ShipmentOutcome::failed(ShipmentError::REJECTED, 'bad_format');
        }

        $conn = $this->connection($credentials);

        if ($conn === null) {
            return ShipmentOutcome::failed(ShipmentError::NOT_CONFIGURED);
        }

        $call = HttpCall::read(BoxNowDescriptor::CODE, $operation, CallKind::ADMIN);
        $accept = $format === 'pdf' ? 'application/pdf' : '*/*';

        try {
            $response = $this->authorized($conn, fn (array $headers) => $this->http->get($conn['host'], $pathPrefix.$format, [], $call, ['Accept' => $accept] + $headers));
        } catch (CourierHttpException) {
            return ShipmentOutcome::failed(ShipmentError::LABEL_UNAVAILABLE);
        }

        if ($response instanceof ShipmentOutcome) {
            return $response;
        }

        if (! $response->successful()) {
            $closed = BoxNowErrors::classify($response->status, $response->json(), false);

            return ShipmentOutcome::failed(in_array($closed, [ShipmentError::AUTH_FAILED, ShipmentError::ACCOUNT_DISABLED, ShipmentError::RATE_LIMITED], true) ? $closed : ShipmentError::LABEL_UNAVAILABLE, BoxNowErrors::codeOf($response->json()) ?? 'http_'.$response->status, $response->status);
        }

        $valid = $format === 'pdf' ? str_starts_with($response->body, '%PDF') : ($response->body !== '' && str_contains($response->body, '^XA'));

        // The "pdf" of a LabelDocument holds the bytes of whichever format was asked for.
        return $valid ? ShipmentOutcome::ok($response->status, null, [], new LabelDocument($response->body)) : ShipmentOutcome::failed(ShipmentError::LABEL_UNAVAILABLE, 'bad_body', $response->status);
    }

    /**
     * Runs one call with a token; a 401 forgets the token, takes ONE fresh one and sends the call ONCE more.
     * Returns a ShipmentOutcome only when no token could be had (nothing was sent).
     *
     * @param  array{host: string, clientId: string, clientSecret: string, partnerId: ?string, key: string}  $conn
     * @param  Closure(array<string, string>): CourierResponse  $send
     *
     * @throws CourierHttpException from the call itself
     */
    private function authorized(array $conn, Closure $send): CourierResponse|ShipmentOutcome
    {
        $token = $this->token($conn, false);

        if ($token instanceof ShipmentOutcome) {
            return $token;
        }

        $response = $send($this->headers($conn, $token));

        if ($response->status !== 401) {
            return $response;
        }

        $this->tokens->forget($conn['key']);
        $token = $this->token($conn, true);

        return $token instanceof ShipmentOutcome ? $token : $send($this->headers($conn, $token));
    }

    /** @param array{host: string, clientId: string, clientSecret: string, partnerId: ?string, key: string} $conn */
    private function token(array $conn, bool $fresh): string|ShipmentOutcome
    {
        if (! $fresh) {
            $cached = $this->tokens->get($conn['key']);

            if ($cached !== null && $cached !== '') {
                return $cached;
            }
        }

        try {
            $response = $this->http->postJson($conn['host'], '/api/v1/auth-sessions', [
                'grant_type' => 'client_credentials',
                'client_id' => $conn['clientId'],
                'client_secret' => $conn['clientSecret'],
            ], HttpCall::read(BoxNowDescriptor::CODE, 'auth_sessions', CallKind::ADMIN));
        } catch (CourierHttpException $e) {
            return in_array($e->closedCode, [CourierHttpException::HOST_NOT_ALLOWED, CourierHttpException::SCHEME_NOT_ALLOWED, CourierHttpException::INVALID_REQUEST], true)
                ? ShipmentOutcome::failed(ShipmentError::NOT_CONFIGURED)
                : ShipmentOutcome::failed(ShipmentError::COURIER_UNAVAILABLE, $e->closedCode);
        }

        $json = $response->json();
        $token = $response->successful() && is_array($json) && is_string($json['access_token'] ?? null) && $json['access_token'] !== '' ? $json['access_token'] : null;

        if ($token === null) {
            return match (true) {
                in_array($response->status, [400, 401], true) => ShipmentOutcome::failed(ShipmentError::AUTH_FAILED, null, $response->status),
                $response->status === 403 => ShipmentOutcome::failed(ShipmentError::ACCOUNT_DISABLED, null, $response->status),
                $response->status === 429 => ShipmentOutcome::failed(ShipmentError::RATE_LIMITED, null, $response->status),
                // The courier is down (5xx) or answered something that is no token: nothing was sent, safe to repeat.
                $response->status >= 500 || $response->successful() => ShipmentOutcome::failed(ShipmentError::COURIER_UNAVAILABLE, 'http_'.$response->status, $response->status),
                default => ShipmentOutcome::failed(ShipmentError::REJECTED, 'auth_unavailable', $response->status),
            };
        }

        $ttl = (is_int($json['expires_in'] ?? null) ? $json['expires_in'] : 0) - self::TOKEN_MARGIN_SECONDS;

        if ($ttl > 0) {
            $this->tokens->put($conn['key'], $token, $ttl);
        }

        return $token;
    }

    /**
     * @param  array{host: string, clientId: string, clientSecret: string, partnerId: ?string, key: string}  $conn
     * @return array<string, string>
     */
    private function headers(array $conn, string $token): array
    {
        return ['Authorization' => 'Bearer '.$token] + ($conn['partnerId'] !== null ? ['X-PartnerID' => $conn['partnerId']] : []);
    }

    /** @return array{host: string, clientId: string, clientSecret: string, partnerId: ?string, key: string}|null */
    private function connection(CourierCredentials $credentials): ?array
    {
        $host = (new BoxNowDescriptor)->apiHost($credentials->value('api_host'));
        $clientId = $credentials->value('client_id');
        $clientSecret = $credentials->value('client_secret');

        if ($host === null || $clientId === null || $clientSecret === null) {
            return null;
        }

        return [
            'host' => $host,
            'clientId' => $clientId,
            'clientSecret' => $clientSecret,
            'partnerId' => $credentials->value('partner_id'),
            // A hash of the client id and the environment: switching the environment never shares a token.
            'key' => hash('sha256', BoxNowDescriptor::CODE.'|'.$credentials->environment()->value.'|'.$clientId),
        ];
    }

    /**
     * A call that produced no answer. A refusal by our own client means nothing was sent (failed); everything else on a WRITE may have
     * reached BOX NOW (unknown). A read that fails is unknown too: we could not tell.
     *
     * @param  array<string, mixed>  $requestSnapshot
     */
    private function transportFailure(CourierHttpException $e, array $requestSnapshot = []): ShipmentOutcome
    {
        return match ($e->closedCode) {
            CourierHttpException::HOST_NOT_ALLOWED, CourierHttpException::SCHEME_NOT_ALLOWED => ShipmentOutcome::failed(ShipmentError::NOT_CONFIGURED, null, null, $requestSnapshot),
            CourierHttpException::INVALID_REQUEST => ShipmentOutcome::failed(ShipmentError::REJECTED, 'invalid_request', null, $requestSnapshot),
            default => ShipmentOutcome::unknown($e->closedCode, $e->httpStatus, $requestSnapshot),
        };
    }

    /**
     * @param  array<mixed>|null  $json
     * @param  array<string, mixed>  $requestSnapshot
     */
    private function failure(CourierResponse $response, ?array $json, bool $isCreate, array $requestSnapshot = []): ShipmentOutcome
    {
        $closed = BoxNowErrors::classify($response->status, $json, $isCreate);
        $code = BoxNowErrors::codeOf($json) ?? 'http_'.$response->status;
        $snapshot = $this->responseSnapshot($response->status, $json);

        return $closed === ShipmentError::UNKNOWN_OUTCOME
            ? ShipmentOutcome::unknown($code, $response->status, $requestSnapshot, $snapshot)
            : ShipmentOutcome::failed($closed, $code, $response->status, $requestSnapshot, $snapshot);
    }

    private function withRequestSnapshot(ShipmentOutcome $outcome, array $snapshot): ShipmentOutcome
    {
        return ShipmentOutcome::failed((string) $outcome->errorCode, $outcome->courierCode, $outcome->httpStatus, $snapshot);
    }

    /**
     * THE WHITELIST: the status, the request id, the parcel ids, BOX NOW's error code and the NAMES of the complained-about fields.
     * Nothing else of an answer is ever kept, so an unknown field (a name, a phone, an address) can never reach a table.
     *
     * @param  array<mixed>|null  $json
     * @return array<string, mixed>
     */
    private function responseSnapshot(int $status, ?array $json): array
    {
        $snapshot = ['status' => $status];

        $id = self::safeId($json['id'] ?? $json['referenceNumber'] ?? null);

        if ($id !== null) {
            $snapshot['id'] = $id;
        }

        $parcels = self::parcelIds($json['parcels'] ?? null);

        if ($parcels !== null && $parcels !== []) {
            $snapshot['parcels'] = array_map(static fn (string $parcel): array => ['id' => $parcel], $parcels);
        }

        // A P410 answer names the parcels of the existing order with that number: a HINT for staff, never enough alone to resolve a shipment.
        $existing = self::parcelIdList($json['parcelIds'] ?? null);

        if ($existing !== []) {
            $snapshot['parcel_ids'] = $existing;
        }

        $code = BoxNowErrors::codeOf($json);

        if ($code !== null) {
            $snapshot['error_code'] = strtolower($code);
        }

        $fields = BoxNowErrors::fieldNames($json);

        if ($fields !== []) {
            $snapshot['error_fields'] = $fields;
        }

        return CourierRedactor::redact($snapshot);
    }

    /** @return list<string>|null null when `parcels` is not a list of {id}: every id must be safe or the whole answer is not trusted */
    private static function parcelIds(mixed $parcels): ?array
    {
        if (! is_array($parcels) || ! array_is_list($parcels)) {
            return null;
        }

        $ids = [];

        foreach ($parcels as $parcel) {
            $id = is_array($parcel) ? self::safeId($parcel['id'] ?? null) : null;

            if ($id === null) {
                return null;
            }

            $ids[] = $id;
        }

        return $ids;
    }

    /** @return list<string> the safe ids of a plain list of ids (at most 10), nothing when it is anything else */
    private static function parcelIdList(mixed $ids): array
    {
        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > 10) {
            return [];
        }

        $out = [];

        foreach ($ids as $id) {
            $safe = self::safeId($id);

            if ($safe === null) {
                return [];
            }

            $out[] = $safe;
        }

        return $out;
    }

    private static function safeId(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        return is_string($value) && preg_match(BoxNowDeliveryRequest::SAFE_ID, $value) === 1 ? $value : null;
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $value === '' ? null : mb_substr($value, 0, 200);
    }
}
