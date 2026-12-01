<?php

namespace EasyCo\Shipping\Carrier;

/**
 * The closed result of one gateway call (courier-integration-design.md §15.4): a status, a closed error code, the optional courier's
 * own short code, and ONLY what is safe to keep: no courier text, no body, no URL, no header, no token, no contact data.
 *
 * `courierCode` is the courier's short error code, kept only when it matches [a-z0-9_.-]{1,40} (lower-cased). The snapshots are
 * what the shipments service may store (the request one has no contact field, the response one is a whitelist), both already
 * passed through CourierRedactor.
 */
final class ShipmentOutcome
{
    /**
     * @param  list<string>  $parcelIds
     * @param  array<string, mixed>  $requestSnapshot
     * @param  array<string, mixed>  $responseSnapshot
     */
    private function __construct(
        public readonly OutcomeStatus $status,
        public readonly ?string $errorCode = null,
        public readonly ?string $courierCode = null,
        public readonly ?int $httpStatus = null,
        public readonly ?CreatedShipment $shipment = null,
        public readonly array $parcelIds = [],
        public readonly ?LabelDocument $label = null,
        public readonly array $requestSnapshot = [],
        public readonly array $responseSnapshot = [],
    ) {}

    /**
     * @param  list<string>  $parcelIds
     * @param  array<string, mixed>  $requestSnapshot
     * @param  array<string, mixed>  $responseSnapshot
     */
    public static function ok(?int $httpStatus = null, ?CreatedShipment $shipment = null, array $parcelIds = [], ?LabelDocument $label = null, array $requestSnapshot = [], array $responseSnapshot = []): self
    {
        return new self(OutcomeStatus::OK, null, null, $httpStatus, $shipment, $parcelIds, $label, $requestSnapshot, $responseSnapshot);
    }

    /**
     * @param  array<string, mixed>  $requestSnapshot
     * @param  array<string, mixed>  $responseSnapshot
     */
    public static function failed(string $errorCode, ?string $courierCode = null, ?int $httpStatus = null, array $requestSnapshot = [], array $responseSnapshot = []): self
    {
        return new self(OutcomeStatus::FAILED, $errorCode, self::cleanCode($courierCode), $httpStatus, null, [], null, $requestSnapshot, $responseSnapshot);
    }

    /**
     * @param  array<string, mixed>  $requestSnapshot
     * @param  array<string, mixed>  $responseSnapshot
     */
    public static function unknown(?string $courierCode = null, ?int $httpStatus = null, array $requestSnapshot = [], array $responseSnapshot = []): self
    {
        return new self(OutcomeStatus::UNKNOWN, ShipmentError::UNKNOWN_OUTCOME, self::cleanCode($courierCode), $httpStatus, null, [], null, $requestSnapshot, $responseSnapshot);
    }

    public function isOk(): bool
    {
        return $this->status === OutcomeStatus::OK;
    }

    private static function cleanCode(?string $code): ?string
    {
        $code = $code === null ? null : strtolower($code);

        return $code !== null && preg_match('/^[a-z0-9_.-]{1,40}$/D', $code) === 1 ? $code : null;
    }

    /** Never prints a label or a snapshot. */
    public function __debugInfo(): array
    {
        return ['status' => $this->status->value, 'errorCode' => $this->errorCode, 'courierCode' => $this->courierCode, 'httpStatus' => $this->httpStatus];
    }
}
