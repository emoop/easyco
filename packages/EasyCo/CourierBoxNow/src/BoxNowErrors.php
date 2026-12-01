<?php

namespace EasyCo\CourierBoxNow;

use EasyCo\Shipping\Carrier\ShipmentError;

/**
 * Reads BOX NOW's error answer and maps it to OUR closed codes (courier-integration-design.md §15.6). The structured `Pxxx` code
 * decides; the HTTP status is next; matching words in the message is the LAST resort (only for an answer with NO structured code at all)
 * and never decides created vs failed. The
 * courier's message is read here and thrown away: it is never returned, stored or logged.
 */
final class BoxNowErrors
{
    /** BOX NOW code -> closed code (guide v1.65, owner decisions 2026-12-01). */
    private const BY_CODE = [
        'P401' => ShipmentError::INVALID_ORIGIN,
        'P402' => ShipmentError::LOCKER_UNAVAILABLE,
        'P405' => ShipmentError::PHONE_INVALID,
        'C404' => ShipmentError::PHONE_INVALID,
        'P406' => ShipmentError::REJECTED,
        'P421' => ShipmentError::REJECTED,
        'P408' => ShipmentError::REJECTED,
        'P400' => ShipmentError::REJECTED,
        'P411' => ShipmentError::COD_NOT_ALLOWED,
        'P416' => ShipmentError::COD_NOT_ALLOWED,
        'P420' => ShipmentError::CANNOT_CANCEL,
        'P440' => ShipmentError::NOT_CONFIGURED,
        'P441' => ShipmentError::NOT_CONFIGURED,
        'P466' => ShipmentError::ACCOUNT_OVERDUE,
        'X403' => ShipmentError::ACCOUNT_DISABLED,
        // The address-field answers (403 in the guide) are a bad REQUEST, not a disabled account.
        'P461' => ShipmentError::REJECTED,
        'P462' => ShipmentError::REJECTED,
        'P464' => ShipmentError::REJECTED,
        'P465' => ShipmentError::REJECTED,
    ];

    /** The short, fixed last-resort list: lower-case words in the message -> closed code. */
    private const KEYWORDS = [
        'locker' => ShipmentError::LOCKER_UNAVAILABLE,
        'apm' => ShipmentError::LOCKER_UNAVAILABLE,
        'destination' => ShipmentError::LOCKER_UNAVAILABLE,
        'origin' => ShipmentError::INVALID_ORIGIN,
        'warehouse' => ShipmentError::INVALID_ORIGIN,
        'phone' => ShipmentError::PHONE_INVALID,
    ];

    /**
     * BOX NOW's own `Pxxx` / `Xxxx` / `Cxxx` code from the usual places of an error body, upper-cased; null when there is none.
     *
     * @param  array<mixed>|null  $json
     */
    public static function codeOf(?array $json): ?string
    {
        if ($json === null) {
            return null;
        }

        $candidates = [
            $json['code'] ?? null,
            is_array($json['error'] ?? null) ? ($json['error']['code'] ?? null) : ($json['error'] ?? null),
            is_array($json['errors'][0] ?? null) ? ($json['errors'][0]['code'] ?? null) : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) || is_int($candidate)) {
                $code = strtoupper(trim((string) $candidate));

                if (preg_match('/^[A-Z][0-9]{3}$/D', $code) === 1) {
                    return $code;
                }
            }
        }

        return null;
    }

    /**
     * The NAMES of the fields the answer complains about (never their values).
     *
     * @param  array<mixed>|null  $json
     * @return list<string>
     */
    public static function fieldNames(?array $json): array
    {
        $names = [];

        $errors = $json['errors'] ?? [];

        foreach (is_array($errors) ? $errors : [] as $error) {
            foreach (['field', 'param', 'parameter'] as $key) {
                if (is_array($error) && is_string($error[$key] ?? null) && preg_match('/^[A-Za-z0-9_.\[\]-]{1,40}$/D', $error[$key]) === 1) {
                    $names[] = $error[$key];
                }
            }
        }

        return array_slice(array_values(array_unique($names)), 0, 10);
    }

    /** The closed code a BOX NOW `Pxxx` maps to, or null when the table does not know it. */
    public static function byCode(?string $code): ?string
    {
        return $code === null ? null : (self::BY_CODE[$code] ?? null);
    }

    /**
     * The closed code of a NON-2xx answer. UNKNOWN_OUTCOME means "the courier may have acted" (409, 5xx and, on a create, P410);
     * the caller decides what that means for its operation.
     *
     * @param  array<mixed>|null  $json
     */
    public static function classify(int $status, ?array $json, bool $isCreate): string
    {
        $code = self::codeOf($json);

        if ($code === 'P410') {
            return $isCreate ? ShipmentError::UNKNOWN_OUTCOME : ShipmentError::REJECTED;
        }

        $mapped = self::byCode($code);

        if ($mapped !== null) {
            return $mapped;
        }

        return match (true) {
            $status === 401 => ShipmentError::AUTH_FAILED,
            $status === 403 => ShipmentError::ACCOUNT_DISABLED,
            $status === 429 => ShipmentError::RATE_LIMITED,
            $status === 409 || $status >= 500 => ShipmentError::UNKNOWN_OUTCOME,
            // A structured Pxxx code we do not know is a bad request and nothing more: the TEXT is never read for it (COUR-3a.4).
            $code !== null => ShipmentError::REJECTED,
            default => self::byKeyword($json) ?? ShipmentError::REJECTED,
        };
    }

    /** @param array<mixed>|null $json */
    private static function byKeyword(?array $json): ?string
    {
        $text = '';

        foreach ([$json['message'] ?? null, is_array($json['error'] ?? null) ? ($json['error']['message'] ?? null) : null, $json['description'] ?? null] as $part) {
            $text .= ' '.(is_string($part) ? strtolower($part) : '');
        }

        foreach (self::KEYWORDS as $word => $closed) {
            if (str_contains($text, $word)) {
                return $closed;
            }
        }

        return null;
    }
}
