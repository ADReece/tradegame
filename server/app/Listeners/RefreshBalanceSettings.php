<?php

namespace App\Listeners;

use App\Game\BalanceSettings;
use Laravel\Octane\Events\RequestReceived;

/**
 * Octane workers boot once and serve many requests: pick up a newly published
 * balance version on the worker's own app, which every request is cloned from.
 */
class RefreshBalanceSettings
{
    public function handle(RequestReceived $event): void
    {
        BalanceSettings::boot($event->app);
    }
}
