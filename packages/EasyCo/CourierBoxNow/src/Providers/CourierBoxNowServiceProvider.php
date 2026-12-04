<?php

namespace EasyCo\CourierBoxNow\Providers;

use EasyCo\CourierBoxNow\BoxNowCatalogue;
use EasyCo\CourierBoxNow\BoxNowCheckoutMap;
use EasyCo\CourierBoxNow\BoxNowDescriptor;
use EasyCo\CourierBoxNow\BoxNowGateway;
use EasyCo\CourierBoxNow\BoxNowOptions;
use EasyCo\CourierBoxNow\BoxNowSizes;
use EasyCo\CourierBoxNow\BoxNowTrackingLink;
use EasyCo\Shipping\Carrier\CarrierCapability;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\CarrierRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Installs BOX NOW (courier-integration-design.md §2.1). REGISTRATION MEANS INSTALLED, NOT ENABLED: the courier is switched on
 * by the merchant on the «Куриери» page and does nothing before that (no schedule, no request, no resolvable provider).
 *
 * Registered in boot(), after every provider's register(), so the CarrierRegistry singleton is the Shipping package's one instance
 * whatever the discovery order of the packages is.
 */
class CourierBoxNowServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CarrierCapability::PICKUP->containerKey(BoxNowDescriptor::CODE), BoxNowCatalogue::class);
        $this->app->bind(CarrierRegistration::descriptorKey(BoxNowDescriptor::CODE), BoxNowDescriptor::class);
        $this->app->bind(CarrierRegistration::optionsKey(BoxNowDescriptor::CODE), BoxNowOptions::class);
        $this->app->bind(CarrierRegistration::trackingKey(BoxNowDescriptor::CODE), BoxNowTrackingLink::class);
        $this->app->bind(CarrierRegistration::mapKey(BoxNowDescriptor::CODE), BoxNowCheckoutMap::class);
        // COUR-3a.4: the voucher gateway for the shipments service.
        $this->app->bind(CarrierRegistration::vouchersKey(BoxNowDescriptor::CODE), BoxNowGateway::class);
        // COUR-3a.5: the SAME gateway is what the `label` capability points at, so «Товарителници» offers «С един клик» for BOX NOW (CourierDirectory::hasGateway()).
        // Nothing resolves it through ShippingProviderResolver::shipmentGateway() (the older, exception-based contract nobody implements): the shipments service
        // reads the vouchers key above.
        $this->app->bind(CarrierCapability::LABEL->containerKey(BoxNowDescriptor::CODE), BoxNowGateway::class);
        $this->app->bind(CarrierRegistration::sizesKey(BoxNowDescriptor::CODE), BoxNowSizes::class);
    }

    public function boot(): void
    {
        $this->app->make(CarrierRegistry::class)->register(new CarrierRegistration(BoxNowDescriptor::CODE, 'BOX NOW', [CarrierCapability::PICKUP, CarrierCapability::LABEL]));
    }
}
