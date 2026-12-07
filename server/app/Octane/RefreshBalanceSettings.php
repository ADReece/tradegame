<?php

namespace App\Octane;

use App\Game\BalanceSettings;
use Laravel\Octane\Events\RequestReceived;

/**
 * Octane workers boot once and serve many requests: pick up a newly published
 * balance version for this request (its sandbox, whose config Octane has just
 * cloned) and for the worker app that later requests are cloned from.
 *
 * Registered in config/octane.php after Octane's own sandbox listeners, which
 * also point the cache at the request; not in app/Listeners, where event
 * discovery would register it a second time.
 */
class RefreshBalanceSettings
{
    public function handle(RequestReceived $event): void
    {
        BalanceSettings::boot($event->sandbox);
        BalanceSettings::boot($event->app);
    }
}
