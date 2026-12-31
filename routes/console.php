<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('invites:prune')->daily();

// Hourly, not daily: each Household's day starts and ends in its own time zone.
Schedule::command('subscriptions:advance-dates')->hourly()->withoutOverlapping();
