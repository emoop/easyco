<?php

namespace Tests\Fixtures\CheckModule\Clean\src;

use EasyCo\Modules\GateDecision;
use EasyCo\Modules\ModuleGate;
use EasyCo\Order\Order;
use EasyCo\Shipping\Carrier\CallKind;
use EasyCo\Shipping\Carrier\CourierCredentials;
use EasyCo\Shipping\Carrier\HttpCall;
use EasyCo\Shipping\Carrier\ShipmentRequest;
use EasyCo\Shipping\Exceptions\CourierHttpException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Every way the checker follows a core member, all of them listed (the module's own table is `check_clean_things`). */
final class Uses
{
    public function __construct(private readonly ModuleGate $gate) {}

    public function environment(CourierCredentials $credentials): string
    {
        return $credentials->environment()->value;
    }

    public function call(): HttpCall
    {
        return HttpCall::read('econt', 'profile', CallKind::ADMIN);
    }

    public function why(): string
    {
        $decision = $this->gate->decide('check-clean', 'things.make');

        return $decision->reason->value;
    }

    public function again(): bool
    {
        return $this->decision()->allowed;
    }

    private function decision(): GateDecision
    {
        return app(ModuleGate::class)->decide('check-clean', 'things.make');
    }

    public function pickup(ShipmentRequest $request): bool
    {
        return $request->isPickupPoint() && $request->weightGrams > 0;
    }

    public function money(Order $order): int
    {
        return $order->subtotal()->minorValue();
    }

    public function status(Throwable $e): ?int
    {
        return $e instanceof CourierHttpException ? $e->httpStatus : null;
    }

    public function ours(): int
    {
        DB::table('check_clean_things')->insert(['name' => 'x']);

        return DB::table('check_clean_things')->count();
    }
}
