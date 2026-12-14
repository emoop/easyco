<?php

namespace Tests\Support;

use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Collection;

/**
 * The notifications that were sent and not yet read, read the way Filament's own assertNotified reads them.
 * Since Filament 5.12 a notification goes to the NotificationMailbox (not to the session key `filament.notifications`),
 * and mounting the Notifications component pulls it only on a real page load. Reading consumes the notifications.
 */
trait ReadsSentNotifications
{
    private function pulledNotifications(): Collection
    {
        app(NotificationMailbox::class)->flush();

        $component = new Notifications;
        $component->mount();
        $component->pullNotifications();

        return $component->notifications;
    }
}
