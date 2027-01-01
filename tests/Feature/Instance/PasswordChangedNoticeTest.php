<?php

namespace Tests\Feature\Instance;

use App\Actions\Instance\CreateResetLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

/**
 * Whoever holds a reset link can set the User's password, the admin who made it included (ADR 0025). So that a password
 * nobody asked for is noticed, the User gets a plain notice once the link is used, while email reaches people.
 */
class PasswordChangedNoticeTest extends TestCase
{
    use RefreshDatabase;

    private User $sanne;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sanne = User::factory()->create(['email' => 'sanne@example.com', 'locale' => 'nl']);
        $this->token = app(CreateResetLink::class)->handle(User::factory()->instanceAdmin()->create(), $this->sanne)->token;
    }

    private function choosePassword(string $token): TestResponse
    {
        return $this->post(route('reset-link.update', $token), ['password' => 'a-new-password', 'password_confirmation' => 'a-new-password']);
    }

    /**
     * What the in-memory mailer of emailIsSetUp() was asked to send.
     *
     * @return list<SentMessage>
     */
    private function sent(): array
    {
        return Mail::mailer('delivered')->getSymfonyTransport()->messages()->all();
    }

    public function test_the_user_is_told_in_their_own_language_that_the_password_was_changed(): void
    {
        $this->emailIsSetUp();

        $this->choosePassword($this->token);

        $this->assertCount(1, $this->sent());

        $message = $this->sent()[0]->getOriginalMessage();

        $this->assertSame('sanne@example.com', $message->getTo()[0]->getAddress());
        $this->assertSame(__('Your Abonemen password was changed', locale: 'nl'), $message->getSubject());
        $this->assertNotSame('Your Abonemen password was changed', $message->getSubject());
    }

    public function test_the_notice_has_no_link_and_says_nothing_about_who_or_how(): void
    {
        $this->emailIsSetUp();

        $this->choosePassword($this->token);

        $body = $this->sent()[0]->getOriginalMessage()->getTextBody();

        $this->assertStringNotContainsString('http', $body);
        $this->assertStringNotContainsString($this->token, $body);
        $this->assertStringNotContainsString('Ada', $body);
        $this->assertStringNotContainsString('admin', strtolower($body));
    }

    public function test_nothing_is_sent_while_email_does_not_reach_people(): void
    {
        Mail::fake();

        $this->choosePassword($this->token);

        $this->assertTrue(password_verify('a-new-password', $this->sanne->refresh()->password));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_nothing_is_sent_for_a_link_that_cannot_be_used(): void
    {
        $this->emailIsSetUp();

        $this->choosePassword('not-a-token');
        $this->choosePassword($this->token);
        $this->choosePassword($this->token);

        // Once, for the one use that worked.
        $this->assertCount(1, $this->sent());
    }

    public function test_a_notice_that_cannot_be_sent_does_not_undo_the_change(): void
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp://user:secret@mail.example.com refused'));
        $this->emailIsSetUp();
        Log::spy();

        $this->choosePassword($this->token)->assertRedirect(route('login'));

        $this->assertTrue(password_verify('a-new-password', $this->sanne->refresh()->password));
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => ! str_contains(json_encode($context), 'secret'));
    }
}
