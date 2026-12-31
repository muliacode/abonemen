<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('invites:prune')->daily();

// Hourly, not daily: each Household's day starts and ends in its own time zone.
Schedule::command('subscriptions:advance-dates')->hourly()->withoutOverlapping();

// A Price change dated in the future takes effect on its own day in the Household's time zone.
Schedule::command('subscriptions:sync-prices')->hourly()->withoutOverlapping();

// Also hourly, for the same reason: a Paused Subscription resumes, and a Cancelled one ends, when its date comes in the
// Household's own time zone. Safe to run again at any time.
Schedule::command('subscriptions:apply-lifecycle')->hourly()->withoutOverlapping();

// A Commitment with a renewal length rolls on to its next term on the day it ends, in the Household's time zone.
// Idempotent, so a missed or repeated run changes nothing wrongly.
Schedule::command('subscriptions:roll-commitments')->hourly()->withoutOverlapping();

// Reminders are sent from here, for each Household on its own day and only while its email connection is on. Each one is
// claimed before it is sent, so a repeated or overlapping run sends nothing twice.
// The lock expires before the next hour, so a run that died never blocks the ones after it for a day.
Schedule::command('reminders:send')->hourly()->withoutOverlapping(55);
