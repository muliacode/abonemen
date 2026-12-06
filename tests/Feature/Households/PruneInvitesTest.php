<?php

namespace Tests\Feature\Households;

use App\Actions\Households\AcceptInvite;
use App\Actions\Households\CreateInvite;
use App\Actions\Households\RevokeInvite;
use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\Invite;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An Invite that is no longer pending is kept for 30 days, so that its link is still refused as unusable, and then
 * removed. A pending one is never removed.
 */
class PruneInvitesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->household = Household::factory()->withUser($this->owner, HouseholdRole::Owner)->create();
    }

    private function invite(string $email)
    {
        return app(CreateInvite::class)->handle($this->household, $this->owner, $email, HouseholdRole::Viewer);
    }

    public function test_invites_are_removed_thirty_days_after_they_stopped_being_pending(): void
    {
        $expired = $this->invite('expired@example.com');
        $revoked = $this->invite('revoked@example.com');
        $used = $this->invite('used@example.com');
        app(RevokeInvite::class)->handle($revoked->invite);
        app(AcceptInvite::class)->handle($used->token, User::factory()->create(['email' => 'used@example.com']));

        // Expired a week after it was made, and more than a month has passed since.
        $this->travel(7 + 31)->days();
        $this->artisan('invites:prune')->assertSuccessful();

        $this->assertSame(0, Invite::count());
        $this->assertNull(Invite::findByToken($expired->token));
    }

    public function test_they_are_kept_until_the_thirty_days_have_passed(): void
    {
        $revoked = $this->invite('revoked@example.com');
        app(RevokeInvite::class)->handle($revoked->invite);

        $this->travel(29)->days();
        $this->artisan('invites:prune')->assertSuccessful();

        $this->assertSame(1, Invite::count());
    }

    public function test_a_pending_invite_is_never_removed(): void
    {
        $this->invite('ada@example.com');

        $this->artisan('invites:prune')->assertSuccessful();

        $this->assertSame(1, Invite::pending()->count());
    }

    public function test_an_invite_used_just_now_is_kept_even_though_its_seven_days_are_long_over(): void
    {
        $created = $this->invite('ada@example.com');
        $this->travel(6)->days();
        app(AcceptInvite::class)->handle($created->token, User::factory()->create(['email' => 'ada@example.com']));

        $this->travel(30)->days();
        $this->artisan('invites:prune')->assertSuccessful();
        $this->assertSame(1, Invite::count());

        $this->travel(1)->days();
        $this->artisan('invites:prune')->assertSuccessful();
        $this->assertSame(0, Invite::count());
    }

    public function test_it_runs_every_day(): void
    {
        $scheduled = collect(app(Schedule::class)->events())->first(fn (Event $event) => str_contains($event->command, 'invites:prune'));

        $this->assertNotNull($scheduled);
        $this->assertSame('0 0 * * *', $scheduled->expression);
    }
}
