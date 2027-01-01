<?php

namespace Tests\Feature\Oidc;

use App\Actions\Households\CreateInvite;
use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\Invite;
use App\Models\Member;
use App\Models\OidcIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOidcProvider;
use Tests\TestCase;

/**
 * Signing in through OIDC identifies a User and nothing more (ADR 0028): it finds or makes an account, never a Household and never
 * a Membership, and it never hands an account to someone the provider cannot vouch for.
 */
class OidcIdentifyingTest extends TestCase
{
    use FakesOidcProvider, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpOidcProvider();
    }

    private function refused(string $fragment): void
    {
        $this->assertGuest();
        $this->assertStringContainsString($fragment, session('errors')['default']['messages']['oidc'][0]);
    }

    // A person nobody here knows

    public function test_an_unknown_address_on_a_closed_instance_is_refused_with_a_plain_message(): void
    {
        $this->signInThroughProvider()->assertRedirect(route('login'));

        $this->refused('Registration is closed here');
        $this->assertNull(User::whereEmail('pat@example.com')->first());
        $this->assertSame(0, OidcIdentity::count());
        $this->assertSame(0, Household::count());
    }

    public function test_open_registration_makes_an_account_with_no_household_and_no_membership(): void
    {
        $this->openRegistration();

        $this->signInThroughProvider()->assertRedirect(route('households.index', absolute: false));

        $user = User::whereEmail('pat@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Pat Person', $user->name);
        $this->assertTrue($user->hasVerifiedEmail(), 'The provider vouched for the address.');
        $this->assertFalse($user->is_instance_admin);
        $this->assertSame(0, Household::count(), 'Signing in makes no Household.');
        $this->assertSame(0, Member::count(), 'Signing in joins no Household.');
        $this->assertSame(1, OidcIdentity::where('user_id', $user->id)->count());
    }

    public function test_a_waiting_invite_lets_its_own_address_in_while_registration_is_closed_but_does_not_accept_it(): void
    {
        $owner = User::factory()->create();
        $household = Household::factory()->withUser($owner, HouseholdRole::Owner)->create();
        $created = app(CreateInvite::class)->handle($household, $owner, 'pat@example.com', HouseholdRole::Editor);

        $this->signInThroughProvider();

        $user = User::whereEmail('pat@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertFalse($user->belongsToHousehold($household), 'Joining is the person\'s own click on the Invite.');
        $this->assertTrue(Invite::find($created->invite->id)->isPending());
        $this->assertSame(1, Household::count(), 'No starter Household is made.');
    }

    public function test_an_invite_for_another_address_does_not_open_registration(): void
    {
        $owner = User::factory()->create();
        $household = Household::factory()->withUser($owner, HouseholdRole::Owner)->create();
        app(CreateInvite::class)->handle($household, $owner, 'someone.else@example.com', HouseholdRole::Editor);

        $this->signInThroughProvider();

        $this->refused('Registration is closed here');
        $this->assertNull(User::whereEmail('pat@example.com')->first());
    }

    public function test_a_revoked_or_expired_invite_does_not_open_registration(): void
    {
        $owner = User::factory()->create();
        $household = Household::factory()->withUser($owner, HouseholdRole::Owner)->create();
        $created = app(CreateInvite::class)->handle($household, $owner, 'pat@example.com', HouseholdRole::Editor);
        $created->invite->forceFill(['revoked_at' => now()])->save();

        $this->signInThroughProvider();

        $this->refused('Registration is closed here');
    }

    // The provider's word about the address

    public function test_an_address_the_provider_has_not_verified_is_refused_even_when_an_account_has_it(): void
    {
        User::factory()->create(['email' => 'pat@example.com']);
        $this->tokenClaims = ['email_verified' => false];

        $this->signInThroughProvider();

        $this->refused('has not verified your email address');
        $this->assertSame(0, OidcIdentity::count());
    }

    public function test_a_claim_that_is_missing_or_not_a_boolean_true_is_not_verified(): void
    {
        User::factory()->create(['email' => 'pat@example.com']);

        foreach ([self::REMOVE, 'false', 'yes', 1, null, []] as $claim) {
            $this->tokenClaims = ['email_verified' => $claim];

            $this->signInThroughProvider();

            $this->assertGuest();
            $this->assertSame(0, OidcIdentity::count(), 'email_verified: '.json_encode($claim));
        }
    }

    public function test_the_word_true_counts_for_the_providers_that_send_it_that_way(): void
    {
        $user = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);
        $this->tokenClaims = ['email_verified' => 'true'];

        $this->signInThroughProvider();

        $this->assertAuthenticatedAs($user);
    }

    public function test_no_address_at_all_is_refused(): void
    {
        $this->openRegistration();
        $this->tokenClaims = ['email' => self::REMOVE, 'email_verified' => self::REMOVE];
        unset($this->discovery['userinfo_endpoint']);

        $this->signInThroughProvider();

        $this->refused('did not share an email address');
        $this->assertSame(0, User::count());
    }

    public function test_something_that_is_not_an_address_is_refused(): void
    {
        $this->openRegistration();
        $this->tokenClaims = ['email' => 'not an address'];

        $this->signInThroughProvider();

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    // An account that already has the address

    public function test_an_account_whose_own_address_is_verified_is_linked_and_signed_in(): void
    {
        $user = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);

        $this->signInThroughProvider();

        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, User::count(), 'No second account is made.');
        $this->assertSame(1, OidcIdentity::where('user_id', $user->id)->count());
    }

    public function test_the_address_is_matched_whatever_its_case(): void
    {
        $user = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);
        $this->tokenClaims = ['email' => 'Pat@Example.COM'];

        $this->signInThroughProvider();

        $this->assertAuthenticatedAs($user);
    }

    public function test_an_account_whose_own_address_was_never_verified_is_never_linked(): void
    {
        // Someone registered with an address that is not theirs: the provider's word must not hand them over to the real owner.
        User::factory()->unverified()->create(['email' => 'pat@example.com']);

        $this->signInThroughProvider();

        $this->refused('has not verified that address');
        $this->assertSame(0, OidcIdentity::count());
    }

    public function test_an_account_already_linked_to_another_person_at_the_provider_is_not_given_to_a_second_one(): void
    {
        $user = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);
        $this->signInThroughProvider();
        $this->post(route('logout'));

        // Another person at the provider, who also carries the address.
        $this->tokenClaims = ['sub' => 'subject-2'];
        $this->signInThroughProvider();

        $this->refused('already linked to a different sign-in');
        $this->assertSame(1, OidcIdentity::where('user_id', $user->id)->count());
    }

    public function test_a_known_subject_signs_in_as_its_own_account_whatever_address_the_provider_shows_now(): void
    {
        $user = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);
        $other = User::factory()->withHousehold()->create(['email' => 'other@example.com']);
        $this->signInThroughProvider();
        $this->post(route('logout'));

        // Pat's address at the provider is now the other account's, and is not even verified.
        $this->tokenClaims = ['email' => 'other@example.com', 'email_verified' => false];
        $this->signInThroughProvider();

        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($other->id, auth()->id());
    }

    public function test_the_same_subject_of_another_provider_is_another_person(): void
    {
        $user = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);
        OidcIdentity::create([
            'user_id' => $user->id,
            'provider_index' => OidcIdentity::providerIndex('https://another.example.org'),
            'subject_index' => OidcIdentity::subjectIndex('https://another.example.org', 'subject-1'),
        ]);
        $stranger = User::factory()->withHousehold()->create(['email' => 'stranger@example.com']);
        $this->tokenClaims = ['email' => 'stranger@example.com'];

        $this->signInThroughProvider();

        $this->assertAuthenticatedAs($stranger);
    }

    public function test_signing_in_never_makes_or_unmakes_an_instance_admin(): void
    {
        $plain = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);

        $this->signInThroughProvider();
        $this->assertFalse($plain->fresh()->is_instance_admin);

        $this->post(route('logout'));
        $this->openRegistration();
        $this->tokenClaims = ['sub' => 'subject-9', 'email' => 'fresh@example.com', 'name' => 'Fresh Person'];
        $this->signInThroughProvider();

        $this->assertFalse(User::whereEmail('fresh@example.com')->firstOrFail()->is_instance_admin);
    }

    public function test_what_the_database_keeps_of_a_person_at_the_provider_is_a_keyed_fingerprint(): void
    {
        User::factory()->withHousehold()->create(['email' => 'pat@example.com']);

        $this->signInThroughProvider();

        $row = json_encode(DB::table('oidc_identities')->first());

        $this->assertStringNotContainsString('subject-1', $row);
        $this->assertStringNotContainsString('idp.example.com', $row);
        $this->assertNotSame(hash('sha256', $this->issuer."\nsubject-1"), DB::table('oidc_identities')->value('subject_index'), 'Not a plain hash, which could be guessed.');
    }

    public function test_a_person_who_leaves_takes_their_identity_with_them(): void
    {
        $user = User::factory()->withHousehold()->create(['email' => 'pat@example.com']);
        $this->signInThroughProvider();

        $user->delete();

        $this->assertSame(0, OidcIdentity::count());
    }
}
