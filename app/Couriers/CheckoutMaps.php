<?php

namespace App\Couriers;

use App\Security\Csp\CspSources;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Contracts\CheckoutMap;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WHICH couriers show their own map in the checkout right now (COUR-2b): installed, switched on, «Карта в чекаута» not switched off, and the
 * package has a CheckoutMap. The one answer for the page's button, the quote's `integration.map`, the map-address endpoint and the checkout's
 * headers. Settings only: no courier is called.
 *
 * VAL-2c (a courier package's map is a module's code): a map whose origin() throws or is not an `https://host[:port]` origin (CspSources::isOrigin) is NO map
 * for that courier, in all four places at once (the button, the quote's flag, the endpoint, the headers): it is logged by courier code and class / reason only,
 * and the checkout goes on with the list. The same for a url() that throws or does not stay on the map's own origin (resolved()).
 */
final class CheckoutMaps
{
    /** @var array<string, true> the couriers whose bad map was already logged in this request */
    private array $logged = [];

    public function __construct(
        private readonly CourierDirectory $couriers,
        private readonly CourierSettings $settings,
        private readonly Container $container,
    ) {}

    /** The courier's map, or null when the checkout shows none for it. */
    public function for(string $code): ?CheckoutMap
    {
        $key = CarrierRegistration::mapKey($code);

        if (! $this->couriers->isEnabled($code) || ! $this->settings->mapEnabled($code) || ! $this->container->bound($key)) {
            return null;
        }

        $map = $this->container->make($key);

        return $map instanceof CheckoutMap && $this->originOf($code, $map) !== null ? $map : null;
    }

    /**
     * The map's url and origin for this place, or null (no map, or a map that answered badly). The url must be an absolute https address ON THE MAP'S OWN
     * ORIGIN, with no user, no other port and no whitespace: it is put in an iframe whose `frame-src` is that origin, so anything else would be blocked or worse.
     *
     * @param  array{kind: string, settlement: ?string, postcode: ?string, settlementRef: ?string, shopUrl: string, selectCaption: string, values: array<string, string>}  $context
     * @return array{url: string, origin: string}|null
     */
    public function resolved(string $code, array $context): ?array
    {
        $map = $this->for($code);

        if ($map === null) {
            return null;
        }

        try {
            $url = $map->url($context);
        } catch (Throwable $e) {
            $this->refuse($code, 'url_threw', $e::class);

            return null;
        }

        $origin = (string) $this->originOf($code, $map);
        $parts = is_string($url) ? parse_url($url) : false;

        if (! is_array($parts)
            || preg_match('/\s/', $url) === 1
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || $this->authority($parts) !== $this->authority((array) parse_url($origin))) {
            $this->refuse($code, 'url_not_on_origin');

            return null;
        }

        return ['url' => $url, 'origin' => $origin];
    }

    /** @param array<string, mixed> $parts parse_url() of an https address: `host` or `host:port`, lower case, the https port (443) left out */
    private function authority(array $parts): string
    {
        $port = (int) ($parts['port'] ?? 443);

        return strtolower((string) ($parts['host'] ?? '')).($port === 443 ? '' : ':'.$port);
    }

    /** The origin a map states, when it is a valid one; null (and one log line) when origin() throws or answers badly. */
    private function originOf(string $code, CheckoutMap $map): ?string
    {
        try {
            $origin = $map->origin();
        } catch (Throwable $e) {
            $this->refuse($code, 'origin_threw', $e::class);

            return null;
        }

        if (! is_string($origin) || ! CspSources::isOrigin($origin)) {
            $this->refuse($code, 'origin_invalid');

            return null;
        }

        return $origin;
    }

    /** Code and reason (and the exception class) only: never the origin or url a map sent. One line per courier and reason in a request. */
    private function refuse(string $code, string $reason, ?string $exception = null): void
    {
        if (isset($this->logged[$code.'|'.$reason])) {
            return;
        }

        $this->logged[$code.'|'.$reason] = true;

        Log::warning('Courier checkout map refused.', ['carrier' => $code, 'reason' => $reason, 'exception' => $exception]);
    }

    /** @return array<string, string> courier code => the exact origin of its map, for the couriers that show one */
    public function origins(): array
    {
        $origins = [];

        foreach ($this->couriers->installed() as $descriptor) {
            $map = $this->for($descriptor->code());

            if ($map !== null) {
                $origins[$descriptor->code()] = (string) $this->originOf($descriptor->code(), $map);
            }
        }

        return $origins;
    }

    /** @return list<string> the setting keys origins() reads, for a caller that reads its settings with one `getMany` */
    public function settingKeys(): array
    {
        $keys = [];

        foreach ($this->couriers->installed() as $descriptor) {
            $keys[] = $this->settings->key($descriptor->code(), CourierSettings::ENABLED);
            $keys[] = $this->settings->key($descriptor->code(), CourierSettings::MAP_ENABLED);
        }

        return $keys;
    }
}
