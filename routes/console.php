<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('invites:prune')->daily();

// Hourly, not daily: each Household's day starts and ends in its own time zone. Like the other hourly commands below,
// it is safe to run again, and its lock expires before the next hour, so a run that was killed never blocks the ones
// after it for a day.
Schedule::command('subscriptions:advance-dates')->hourly()->withoutOverlapping(55);

// A Price change dated in the future takes effect on its own day in the Household's time zone.
Schedule::command('subscriptions:sync-prices')->hourly()->withoutOverlapping(55);

// Also hourly, for the same reason: a Paused Subscription resumes, and a Cancelled one ends, when its date comes in the
// Household's own time zone. Safe to run again at any time.
Schedule::command('subscriptions:apply-lifecycle')->hourly()->withoutOverlapping(55);

// A Commitment with a renewal length rolls on to its next term on the day it ends, in the Household's time zone.
// Idempotent, so a missed or repeated run changes nothing wrongly.
Schedule::command('subscriptions:roll-commitments')->hourly()->withoutOverlapping(55);

// Reminders are sent from here, for each Household on its own day and only while its email connection is on. Each one is
// claimed before it is sent, so a repeated or overlapping run sends nothing twice.
// The lock expires before the next hour, so a run that died never blocks the ones after it for a day.
Schedule::command('reminders:send')->hourly()->withoutOverlapping(55);

// Households in Recorded mode get a Due Payment for each charge, on the day it falls in their time zone. It runs after the
// lifecycle command above, so that a Trial that has just started billing is Active. Safe to run again at any time, and a run
// after downtime catches up on the days it missed (ADR 0019).
Schedule::command('payments:generate-due')->hourly()->withoutOverlapping(55);
