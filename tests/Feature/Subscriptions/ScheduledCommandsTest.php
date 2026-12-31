<?php

namespace Tests\Feature\Subscriptions;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * The commands that keep dates and statuses current run every hour. Each is safe to run again, so the lock that stops two
 * runs overlapping must not outlive the hour: a run that was killed would otherwise stop every later run for a day, and
 * dates would stay behind.
 */
class ScheduledCommandsTest extends TestCase
{
    public function test_an_hourly_command_never_blocks_the_next_runs_for_longer_than_an_hour(): void
    {
        $hourly = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => $event->expression === '0 * * * *')
            ->filter(fn (Event $event) => str_contains($event->command, 'subscriptions:') || str_contains($event->command, 'reminders:'));

        $this->assertGreaterThanOrEqual(5, $hourly->count());

        foreach ($hourly as $event) {
            $this->assertTrue($event->withoutOverlapping, $event->command.' may run twice at once.');
            $this->assertLessThan(60, $event->expiresAt, $event->command.' holds its lock for '.$event->expiresAt.' minutes.');
        }
    }
}
