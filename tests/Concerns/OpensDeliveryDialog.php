<?php

namespace Tests\Concerns;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/** Opens «Change delivery» (COUR-2c stage 3), the delivery card's own header action, on the order's view page. */
trait OpensDeliveryDialog
{
    private function deliveryDialog(string|int $orderId): Testable
    {
        app()->forgetScopedInstances();
        $component = Livewire::test(ViewOrder::class, ['record' => $orderId]);
        $component->mountAction(TestAction::make('change_delivery')->schemaComponent(true, 'infolist'));
        $this->assertNotEmpty($component->instance()->mountedActions, 'change_delivery did not mount');

        return $component;
    }

    /** @return array<string, mixed> the state the dialog opened with */
    private function deliveryState(Testable $component): array
    {
        return $component->instance()->mountedActions[0]['data'];
    }
}
