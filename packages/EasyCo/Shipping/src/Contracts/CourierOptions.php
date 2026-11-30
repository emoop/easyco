<?php

namespace EasyCo\Shipping\Contracts;

use EasyCo\Shipping\Carrier\CourierOption;

/**
 * The non-secret, not-per-environment choices an INSTALLED courier offers the merchant (courier-integration-design.md §15.6). Bound as
 * `shipping.carrier.<code>.options` (CarrierRegistration::optionsKey()); optional: a courier without it has no options. The core lists no
 * courier: the «Куриери» page shows what each package declares. Pure: no setting is read here, the application stores and resolves.
 */
interface CourierOptions
{
    /** @return list<CourierOption> in display order */
    public function options(): array;
}
