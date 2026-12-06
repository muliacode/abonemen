<?php

namespace Tests\Feature\Households;

use App\Actions\Households\CreateInvite;
use App\Enums\Connection;
use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\User;
use App\Support\Connections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * The invitation email carries what the Disclosure says (the Household's name, who invited them and the link) and
 * leaves only while the Household's email Connection is on. These tests send through a real mailer whose transport
 * only collects messages: Mail::fake() would skip the gate.
 */
class InvitationEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'array', 'host' => 'smtp.home.example'],
        ]);
        Mail::forgetMailers();

        $this->owner = User::factory()->create(['name' => 'Olivia Owner']);
        $this->household = Household::factory()->withUser($this->owner, HouseholdRole::Owner)->create(['name' => 'The Smiths']);
    }

    private function switchEmailOn(): void
    {
        $connections = app(Connections::class);
        $connections->makeAvailable(Connection::Email);
        $connections->confirm(Connection::Email, $this->household, $this->owner);
    }

    private function invite(string $email = 'ada@example.com')
    {
        return app(CreateInvite::class)->handle($this->household, $this->owner, $email, HouseholdRole::Editor);
    }

    /**
     * @return list<Email>
     */
    private function delivered(): array
    {
        return Mail::mailer()->getSymfonyTransport()->messages()->map(fn ($message) => $message->getOriginalMessage())->all();
    }

    public function test_nothing_is_sent_while_the_connection_is_off_but_the_link_still_works(): void
    {
        $created = $this->invite();

        $this->assertSame([], $this->delivered());
        $this->assertFalse($created->emailed);
        $this->assertTrue($created->invite->isPending());
    }

    public function test_the_email_carries_the_household_the_inviter_and_the_link_and_nothing_more(): void
    {
        $this->switchEmailOn();
        $this->travelTo(now()->setDate(2026, 12, 6)->startOfDay());

        $created = $this->invite('ada@example.com');

        $this->assertTrue($created->emailed);
        $this->assertCount(1, $this->delivered());

        $email = $this->delivered()[0];
        $body = $email->getTextBody();

        $this->assertSame('ada@example.com', $email->getTo()[0]->getAddress());
        $this->assertStringContainsString('The Smiths', $email->getSubject());
        $this->assertStringContainsString('The Smiths', $body);
        $this->assertStringContainsString('Olivia Owner', $body);
        $this->assertStringContainsString($created->url(), $body);
        $this->assertStringContainsString('13 December 2026', $body);
        $this->assertStringNotContainsStringIgnoringCase('editor', $body);
    }

    public function test_the_email_is_written_in_the_language_the_owner_was_using(): void
    {
        $this->switchEmailOn();
        App::setLocale('nl');

        $this->invite();

        $this->assertSame('Je bent uitgenodigd voor The Smiths op Abonemen', $this->delivered()[0]->getSubject());
    }

    public function test_a_mail_server_that_fails_does_not_lose_the_invite(): void
    {
        $this->switchEmailOn();

        // A server that is there to be configured, and then refuses, saying the address in its own words.
        Mail::extend('refusing', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Server smtp.home.example refused ada@example.com');
            }

            public function __toString(): string
            {
                return 'refusing';
            }
        });
        config(['mail.mailers.smtp' => ['transport' => 'refusing', 'host' => 'smtp.home.example']]);
        Mail::forgetMailers();

        Log::spy();

        $created = $this->invite();

        $this->assertFalse($created->emailed);
        $this->assertTrue($created->invite->fresh()->isPending());

        // What the transport says can carry the invited address, so the log names the kind of failure and nothing else.
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $message === 'Invitation email could not be sent.'
            && $context['household_id'] === $this->household->id
            && ! str_contains(json_encode($context), 'ada@example.com'));
    }
}
