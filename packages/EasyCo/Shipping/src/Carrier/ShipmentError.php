<?php

namespace EasyCo\Shipping\Carrier;

/** The CLOSED error codes of a shipment gateway (courier-integration-design.md §15.6). The adapter never returns a courier's text, a body or a URL. */
final class ShipmentError
{
    public const NOT_CONFIGURED = 'not_configured';

    public const AUTH_FAILED = 'auth_failed';

    /** The courier could not be reached for the token step (5xx, timeout, connection lost): nothing was sent, safe to repeat. */
    public const COURIER_UNAVAILABLE = 'courier_unavailable';

    public const ACCOUNT_DISABLED = 'account_disabled';

    public const ACCOUNT_OVERDUE = 'account_overdue';

    public const RATE_LIMITED = 'rate_limited';

    public const PHONE_INVALID = 'phone_invalid';

    public const CURRENCY_UNSUPPORTED = 'currency_unsupported';

    public const COD_NOT_ALLOWED = 'cod_not_allowed';

    public const LOCKER_UNAVAILABLE = 'locker_unavailable';

    public const INVALID_ORIGIN = 'invalid_origin';

    public const REJECTED = 'rejected';

    public const CANNOT_CANCEL = 'cannot_cancel';

    public const UNKNOWN_OUTCOME = 'unknown_outcome';

    public const LABEL_UNAVAILABLE = 'label_unavailable';

    /** SEC-5d: the courier answered, but the waybill number it gave is not a tracking number (TrackingNumber): the attempt is recorded as failed with this code. */
    public const TRACKING_NUMBER_INVALID = 'tracking_number_invalid';

    private function __construct() {}
}
