<?php

namespace App\Couriers;

use EasyCo\Shipping\Carrier\CarrierCapability;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\CarrierRegistry;
use EasyCo\Shipping\Carrier\CourierEnvironment;
use EasyCo\Shipping\Carrier\CourierOption;
use EasyCo\Shipping\Contracts\CourierDescriptor;
use EasyCo\Shipping\Contracts\CourierOptions;
use EasyCo\Shipping\Contracts\TrackingLink;
use Illuminate\Contracts\Container\Container;

/**
 * Which couriers are INSTALLED (registered in the CarrierRegistry with a CourierDescriptor) and which are ENABLED
 * (courier-integration-design.md §2.2): registration is installed, `couriers.<code>.enabled` is enabled, default off.
 *
 * A carrier registered WITHOUT a descriptor (an extension that is not an integrated courier) has no settings page and no
 * way to be switched on or off, so it is not gated: isCallable() is true for it, exactly as before this stage.
 */
final class CourierDirectory
{
    /**
     * VAL-2c: THE names of the three integrated couriers' codes for code that has to say one (validation-architecture.md §3.1, «Courier code»). A string literal
     * `'boxnow'` / `'econt'` / `'speedy'` anywhere else in `app/`, `config/`, `routes/` or a view is refused by `CourierCodeLiteralTest`; a test pins each to its
     * descriptor's own CODE. Anything that has to GUESS a code from stored text asks canonicalCode() instead.
     */
    public const BOXNOW = 'boxnow';

    public const ECONT = 'econt';

    public const SPEEDY = 'speedy';

    /** @var array<string, list<string>> trackingHosts() per courier: a page lists many tracking links, the settings are read once */
    private array $trackingHostsMemo = [];

    public function __construct(
        private readonly CarrierRegistry $registry,
        private readonly Container $container,
        private readonly CourierSettings $settings,
    ) {}

    public function descriptor(string $code): ?CourierDescriptor
    {
        $key = CarrierRegistration::descriptorKey($code);

        if (! $this->registry->has($code) || ! $this->container->bound($key)) {
            return null;
        }

        $descriptor = $this->container->make($key);

        return $descriptor instanceof CourierDescriptor ? $descriptor : null;
    }

    /** @return list<CourierOption> the merchant choices an INSTALLED courier declares (none for a courier without CourierOptions) */
    public function optionsOf(string $code): array
    {
        $key = CarrierRegistration::optionsKey($code);

        if ($this->descriptor($code) === null || ! $this->container->bound($key)) {
            return [];
        }

        $provider = $this->container->make($key);

        return $provider instanceof CourierOptions ? $provider->options() : [];
    }

    /** One declared option of an installed courier, or null. */
    public function optionOf(string $code, string $key): ?CourierOption
    {
        foreach ($this->optionsOf($code) as $option) {
            if ($option->key === $key) {
                return $option;
            }
        }

        return null;
    }

    /** The current value of a declared option (the stored one when allowed, else the default); null when the courier declares no such option. */
    public function option(string $code, string $key): ?string
    {
        $option = $this->optionOf($code, $key);

        return $option === null ? null : $this->settings->option($code, $option);
    }

    /** Can the courier create a waybill by itself: a shipment gateway is registered AND bound (none is, until COUR-3a.3). */
    public function hasGateway(string $code): bool
    {
        $registration = $this->registry->find($code);

        return $registration !== null
            && $registration->provides(CarrierCapability::LABEL)
            && $this->container->bound(CarrierCapability::LABEL->containerKey($code));
    }

    /**
     * «Товарителници» as it BEHAVES: `one_click` only when it is stored AND a gateway exists; a stored `one_click` for a courier without a
     * gateway reads as `manual` (the stored text is never rewritten). A courier without the option is `manual`.
     */
    public function waybillMode(string $code): string
    {
        $stored = $this->option($code, CourierOption::WAYBILLS);

        return $stored === CourierOption::WAYBILLS_ONE_CLICK && $this->hasGateway($code) ? CourierOption::WAYBILLS_ONE_CLICK : CourierOption::WAYBILLS_MANUAL;
    }

    /** The courier's public tracking page for a waybill number, or null (no such courier, no page, or an unconfirmed pattern). */
    public function trackingUrl(string $code, string $number): ?string
    {
        $key = CarrierRegistration::trackingKey($code);

        if ($this->descriptor($code) === null || ! $this->container->bound($key)) {
            return null;
        }

        $link = $this->container->make($key);
        $url = $link instanceof TrackingLink ? $link->trackingUrl($number) : null;

        // VAL-2c: only an absolute https address on a host the courier itself declares is ever printed as a link (see trackingHosts()).
        return is_string($url) && preg_match("~^https://[^\\s\"'<>]+$~D", $url) === 1 && $this->isTrackingHost($code, $url) ? $url : null;
    }

    /**
     * The hosts a courier's tracking page may be on: what its descriptor declares in hosts() (both environments, so a number kept from the other world still
     * links; NOT only while the courier is on, as an old order's number is shown whatever the switch says), and for each declared host its parent domain and
     * `www.` on it. A courier declares the host of its API (`api.speedy.bg`, `ee.econt.com`), while its public page is on the same site's front (`www.speedy.bg`,
     * `www.econt.com`, `boxnow.bg`): the front is the parent of the declared host, which a courier may not state otherwise without widening the hosts it is called on.
     * Exact hosts only: no wildcard, no look-alike.
     *
     * @return list<string>
     */
    public function trackingHosts(string $code): array
    {
        if (isset($this->trackingHostsMemo[$code])) {
            return $this->trackingHostsMemo[$code];
        }

        $descriptor = $this->descriptor($code);

        if ($descriptor === null) {
            return [];
        }

        $hosts = [];

        foreach (CourierEnvironment::cases() as $environment) {
            foreach ($descriptor->hosts($environment, $this->settings->plainValues($descriptor, $environment)) as $declared) {
                $declared = strtolower($declared);
                $labels = explode('.', $declared);
                $parent = count($labels) > 2 ? implode('.', array_slice($labels, 1)) : $declared;

                array_push($hosts, $declared, $parent, 'www.'.$parent);
            }
        }

        return $this->trackingHostsMemo[$code] = array_values(array_unique($hosts));
    }

    private function isTrackingHost(string $code, string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || ($parts['port'] ?? 443) !== 443) {
            return false;
        }

        return in_array(strtolower((string) ($parts['host'] ?? '')), $this->trackingHosts($code), true);
    }

    /** @return list<CourierDescriptor> the installed couriers, in registration order */
    public function installed(): array
    {
        $descriptors = [];

        foreach ($this->registry->all() as $registration) {
            $descriptor = $this->descriptor($registration->code);

            if ($descriptor !== null) {
                $descriptors[] = $descriptor;
            }
        }

        return $descriptors;
    }

    /** @return list<CourierDescriptor> installed AND switched on */
    public function enabled(): array
    {
        return array_values(array_filter($this->installed(), fn (CourierDescriptor $d): bool => $this->settings->isEnabled($d->code())));
    }

    /**
     * FIX-1.1: the SHAPE of the message each courier's own map sends when a point is chosen (storefront-courier-map.js reads the reference by shape, so the script holds no courier
     * code): `locker` = BOX NOW's, `office` = Econt's, `point` = Speedy's. The checkout's map dialog carries it as `data-couriers`. One entry per integrated courier code.
     *
     * @return array<string, string> courier code => shape
     */
    public static function mapShapes(): array
    {
        return [self::BOXNOW => 'locker', self::ECONT => 'office', self::SPEEDY => 'point'];
    }

    /** The name a courier is shown under in a choice (a courier without a translated name shows its code). */
    public static function label(string $code): string
    {
        $key = 'couriers.names.'.$code;
        $text = __($key);

        return $text === $key ? $code : $text;
    }

    /** The comparison key of a courier name: lower case, every run of spaces (a no-break space too) one space, trimmed. */
    public static function nameKey(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $value)));
    }

    /**
     * COUR-2a.6, THE ONE MAPPING of a stored courier text to an integrated courier's CODE: the code itself, or the courier's display name in either
     * language («Спиди», «Speedy»), compared by nameKey(). Only INSTALLED couriers (registered with a descriptor) are known: for any other text there is
     * no code to give, and the text is returned unchanged (a plain courier name stays what it is; no code is invented).
     */
    public function canonicalCode(?string $stored): ?string
    {
        if ($stored === null || trim($stored) === '') {
            return $stored;
        }

        $key = self::nameKey($stored);

        foreach ($this->installed() as $descriptor) {
            $code = $descriptor->code();
            $names = [$code, (string) __('couriers.names.'.$code, [], 'bg'), (string) __('couriers.names.'.$code, [], 'en')];

            foreach ($names as $name) {
                if ($name !== '' && $name !== 'couriers.names.'.$code && self::nameKey($name) === $key) {
                    return $code;
                }
            }
        }

        return $stored;
    }

    /**
     * COUR-2a.6.1: the courier as a PERSON reads it, from whatever an order, a shipment or an address stored. An integrated courier (by canonicalCode: its code,
     * or its display name in either language) is shown under its name in `$locale` («Спиди», «Еконт», «BOX NOW»); any other text is shown as stored; null stays null.
     * Display only: what is stored is never rewritten (an order keeps its history).
     */
    public function displayName(?string $stored, ?string $locale = null): ?string
    {
        $code = $this->canonicalCode($stored);

        if ($code === null || $code === $stored && $this->descriptor($code) === null) {
            return $code;
        }

        $name = (string) __('couriers.names.'.$code, [], $locale);

        return $name !== 'couriers.names.'.$code && $name !== '' ? $name : $code;
    }

    /**
     * Every way a courier is written (COUR-2a.6.1): for an integrated courier its code and its display name in both languages; for any other text, that text.
     * What a page compares a free text against to ask «does this already name the courier?» (a method called «Speedy до офис» does).
     *
     * @return list<string>
     */
    public function aliases(?string $stored): array
    {
        if ($stored === null || trim($stored) === '') {
            return [];
        }

        $code = $this->canonicalCode($stored);

        if ($code === $stored && $this->descriptor($code) === null) {
            return [$stored];
        }

        return array_values(array_unique(array_filter([$code, (string) __('couriers.names.'.$code, [], 'bg'), (string) __('couriers.names.'.$code, [], 'en')], static fn (string $name): bool => $name !== '' && $name !== 'couriers.names.'.$code)));
    }

    /** Does `$text` (a method's name, say) already name the courier `$stored`? Case and spacing ignored, any alias of the courier counts. */
    public function mentions(string $text, ?string $stored): bool
    {
        $haystack = self::nameKey($text);

        foreach ($this->aliases($stored) as $alias) {
            if (self::nameKey($alias) !== '' && str_contains($haystack, self::nameKey($alias))) {
                return true;
            }
        }

        return false;
    }

    public function isEnabled(string $code): bool
    {
        return $this->descriptor($code) !== null && $this->settings->isEnabled($code);
    }

    /** False only for an installed courier that is switched off (treated by the resolver exactly as unknown). */
    public function isCallable(string $code): bool
    {
        return $this->descriptor($code) === null || $this->settings->isEnabled($code);
    }

    /**
     * The exact hosts $code may be called on right now: its declared hosts for its CURRENT environment, and none at all
     * while it is not installed or not enabled.
     *
     * @return list<string>
     */
    public function allowedHosts(string $code): array
    {
        $descriptor = $this->descriptor($code);

        if ($descriptor === null || ! $this->settings->isEnabled($code)) {
            return [];
        }

        $environment = $this->settings->environment($code);

        return array_values(array_unique(array_map(
            'strtolower',
            $descriptor->hosts($environment, $this->settings->plainValues($descriptor, $environment)),
        )));
    }
}
