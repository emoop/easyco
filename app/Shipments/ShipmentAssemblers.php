<?php

namespace App\Shipments;

use App\Services\ActivityLogger;
use EasyCo\Modules\ModulePoints;
use EasyCo\Order\Order;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Exceptions\InvalidCarrierDataException;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Picks the assembler for a courier (X2). The core's ShipmentRequestAssembler is the answer unless a booted module declared an assembler for this courier AND
 * the point is usable now (the module active, and its `waybills.create` feature licensed): then the module's is used.
 *
 * A module's assembler can refuse (ShipmentRefusedException, InvalidCarrierDataException): that refusal is the answer, the same as the core's. Anything else it
 * does wrong (it throws, returns something that is not a draft, a draft that cannot build its own request) is logged and the core's assembler is used: a module
 * never breaks the create. Nothing here reads the licence: ModulePoints asks the gate, and only for a point that CREATES.
 */
final class ShipmentAssemblers
{
    public function __construct(
        private readonly Container $container,
        private readonly ModulePoints $points,
        private readonly ShipmentRequestAssembler $default,
        private readonly ?LoggerInterface $log = null,
    ) {}

    /**
     * @param  array<string, mixed>  $sender
     * @param  array<string, mixed>  $input
     *
     * @throws ShipmentRefusedException
     * @throws InvalidCarrierDataException
     */
    public function assemble(Order $order, string $carrierCode, string $sizeCode, ?string $originRef, array $sender, string $prefix, array $input = []): PreparedShipment
    {
        $module = $this->moduleAssembler($carrierCode);

        if ($module !== null) {
            try {
                $draft = $module->assemble($order, $carrierCode, $sizeCode, $originRef, $sender, $prefix, $input);

                // It must be able to build what the service will ask of it (the same first call the service makes); a draft that cannot is not trusted.
                $draft->toRequest(1);
                $draft->toSpec(1);

                return $draft;
            } catch (ShipmentRefusedException|InvalidCarrierDataException $refusal) {
                throw $refusal;
            } catch (Throwable $e) {
                $this->log?->error('A module\'s shipment assembler for "'.$carrierCode.'" failed and the core\'s was used: '.$e::class);
                $this->journalFailure($order, $carrierCode, $e);
            }
        }

        return $this->default->assemble($order, $carrierCode, $sizeCode, $originRef, $sender, $prefix, $input);
    }

    /**
     * One journal entry per fallback (MOD-7b): the module's code, the carrier, the order and the exception CLASS. Never the message (it may hold anything the
     * module put in it), a payload or a credential. The journal must never break the create: its own failure is swallowed.
     */
    private function journalFailure(Order $order, string $carrierCode, Throwable $e): void
    {
        try {
            $module = $this->points->moduleOf(ModulePoints::ASSEMBLER, $carrierCode) ?? 'unknown';
            $this->container->make(ActivityLogger::class)->logFieldChanged('order', (string) $order->id(), 'module_assembler_failed', null, 'module='.$module.'; carrier='.$carrierCode.'; exception='.$e::class);
        } catch (Throwable) {
            // nothing: the fallback is what matters
        }
    }

    private function moduleAssembler(string $carrierCode): ?ShipmentDraftAssembler
    {
        if (! $this->points->usable(ModulePoints::ASSEMBLER, $carrierCode)) {
            return null;
        }

        $key = CarrierRegistration::assemblerKey($carrierCode);

        try {
            $assembler = $this->container->bound($key) ? $this->container->make($key) : null;
        } catch (Throwable $e) {
            $this->log?->error('A module\'s shipment assembler for "'.$carrierCode.'" could not be built and the core\'s was used: '.$e::class);

            return null;
        }

        return $assembler instanceof ShipmentDraftAssembler ? $assembler : null;
    }
}
