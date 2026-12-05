<?php

use Illuminate\Support\Facades\Schedule;

// Mart's recommended schedule (docs.mart.ps/developers/catalogue/sync): stock and prices from full pages
// every 5-15 minutes, edits hourly, a full reconcile weekly.
Schedule::command('mart:sync-catalog --quick')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('mart:sync-catalog --changed')->hourlyAt(7)->withoutOverlapping();
Schedule::command('mart:sync-catalog')->weeklyOn(5, '04:22')->withoutOverlapping();
Schedule::command('mart:sync-towns')->daily()->withoutOverlapping();
Schedule::command('mart:sync-orders')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('mart:resend-orders')->everyMinute()->withoutOverlapping();
Schedule::command('horizon:snapshot')->everyFiveMinutes(); // feeds Horizon's metrics graphs
