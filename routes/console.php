<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('invites:prune')->daily();

// Hourly, not daily: each Household's day starts and ends in its own time zone.
Schedule::command('subscriptions:advance-dates')->hourly()->withoutOverlapping();

// A Price change dated in the future takes effect on its own day in the Household's time zone.
Schedule::command('subscriptions:sync-prices')->hourly()->withoutOverlapping();
