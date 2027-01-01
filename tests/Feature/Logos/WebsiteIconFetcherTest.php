<?php

namespace Tests\Feature\Logos;

use App\Actions\Households\SeedCategories;
use App\Enums\Connection;
use App\Enums\IconFetch;
use App\Models\Household;
use App\Models\HouseholdConnection;
use App\Models\Member;
use App\Models\Subscription;
use App\Models\SubscriptionLogo;
use App\Support\Connections;
use App\Support\Logos\LogoImage;
use App\Support\Logos\ResolvesHosts;
use App\Support\Logos\WebsiteIconFetcher;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\MakesPictures;
use Tests\Fixtures\Logos\FakeHostResolver;
use Tests\TestCase;

/**
 * Asking a website for its icon: what it sends, what it refuses to reach and how it fails. HTTP and DNS are faked, so
 * no test touches the network, and a request nobody faked fails the test (see TestCase).
 */
class WebsiteIconFetcherTest extends TestCase
{
    use BuildsSubscriptions, MakesPictures, RefreshDatabase;

    private FakeHostResolver $dns;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();

        $this->dns = new FakeHostResolver(['example.com' => ['93.184.216.34'], 'cdn.example.net' => ['151.101.1.1']]);
        $this->app->instance(ResolvesHosts::class, $this->dns);

        $this->switchOn();
    }

    private function switchOn(): void
    {
        app(Connections::class)->makeAvailable(Connection::WebsiteIcon);
        app(Connections::class)->confirm(Connection::WebsiteIcon, $this->household, $this->owner);
    }

    private function fetch(?string $url = 'https://example.com/account/plans?x=1'): IconFetch
    {
        return app(WebsiteIconFetcher::class)->fetch($this->subscription(['url' => $url]));
    }

    private function page(string $links): Response|PromiseInterface
    {
        return Http::response("<html><head>{$links}</head><body>hi</body></html>", 200, ['Content-Type' => 'text/html']);
    }

    private function picture(): PromiseInterface
    {
        return Http::response($this->png(48, 48), 200, ['Content-Type' => 'image/png']);
    }

    public function test_it_fetches_the_icon_a_page_names_and_keeps_it_as_the_logo(): void
    {
        Http::fake([
            'https://example.com/' => $this->page('<link rel="icon" href="/static/icon.png">'),
            'https://example.com/static/icon.png' => $this->picture(),
        ]);

        $subscription = $this->subscription(['url' => 'https://example.com/account/plans?x=1']);

        $this->assertSame(IconFetch::Saved, app(WebsiteIconFetcher::class)->fetch($subscription));

        $logo = SubscriptionLogo::where('subscription_id', $subscription->id)->sole();
        $this->assertSame('website', $logo->source);
        $this->assertSame([128, 128, IMAGETYPE_PNG], $this->describe($logo->bytes()));
    }

    public function test_it_sends_only_the_site_in_a_plain_request(): void
    {
        Http::fake([
            'https://example.com/' => $this->page('<link rel="icon" href="/icon.png">'),
            'https://example.com/icon.png' => $this->picture(),
        ]);

        $this->fetch('https://example.com/account/plans?token=secret#frag');

        Http::assertSentCount(2);
        Http::assertSent(function (Request $request) {
            return ! str_contains($request->url(), 'account')
                && ! str_contains($request->url(), 'secret')
                && $request->header('User-Agent') === ['Abonemen']
                && ! $request->hasHeader('Cookie')
                && ! $request->hasHeader('Authorization')
                && ! $request->hasHeader('Referer')
                && $request->method() === 'GET';
        });
    }

    public function test_an_apple_touch_icon_wins_and_then_the_largest_icon(): void
    {
        Http::fake([
            'https://example.com/' => $this->page('
                <link rel="icon" sizes="16x16" href="/small.png">
                <link rel="icon" sizes="64x64" href="/large.png">
                <link rel="apple-touch-icon" sizes="180x180" href="/touch.png">
                <link rel="icon" href="/logo.svg">
                <link rel="icon" href="/favicon.ico">
                <link rel="mask-icon" href="/mask.svg">'),
            'https://example.com/touch.png' => $this->picture(),
        ]);

        $this->assertSame(IconFetch::Saved, $this->fetch());

        Http::assertSent(fn (Request $request) => $request->url() === 'https://example.com/touch.png');
        Http::assertNotSent(fn (Request $request) => in_array($request->url(), ['https://example.com/logo.svg', 'https://example.com/favicon.ico', 'https://example.com/mask.svg'], true));
    }

    public function test_it_tries_the_next_icon_when_one_is_not_a_picture_it_can_use(): void
    {
        Http::fake([
            'https://example.com/' => $this->page('<link rel="apple-touch-icon" href="/touch.png"><link rel="icon" href="/icon.png">'),
            'https://example.com/touch.png' => Http::response('<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>', 200, ['Content-Type' => 'image/svg+xml']),
            'https://example.com/icon.png' => $this->picture(),
        ]);

        $this->assertSame(IconFetch::Saved, $this->fetch());
    }

    public function test_it_tries_the_default_apple_touch_icon_when_the_page_names_none(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('Not found', 404),
            'https://example.com/apple-touch-icon.png' => $this->picture(),
        ]);

        $this->assertSame(IconFetch::Saved, $this->fetch());
    }

    public function test_a_relative_icon_address_is_read_from_where_the_page_is(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('', 302, ['Location' => '/en/home/']),
            'https://example.com/en/home/' => $this->page('<link rel="icon" href="../assets/./i.png">'),
            'https://example.com/en/assets/i.png' => $this->picture(),
        ]);

        $this->assertSame(IconFetch::Saved, $this->fetch());
    }

    public function test_a_site_with_nothing_usable_ends_quietly_and_keeps_the_logo_it_had(): void
    {
        $subscription = $this->subscription(['url' => 'https://example.com']);
        SubscriptionLogo::create(['household_id' => $this->household->id, 'subscription_id' => $subscription->id, 'image' => base64_encode($this->png()), 'source' => 'upload']);

        Http::fake(['*' => Http::response('nothing here', 404)]);

        $this->assertSame(IconFetch::NoIcon, app(WebsiteIconFetcher::class)->fetch($subscription));
        $this->assertSame('upload', $subscription->logo()->first()->source);
    }

    public function test_a_site_that_cannot_be_reached_never_breaks_anything(): void
    {
        Http::fake(fn () => throw new ConnectionException('Could not resolve host'));

        $this->assertSame(IconFetch::NoIcon, $this->fetch());
    }

    public function test_an_answer_that_is_too_large_is_ignored(): void
    {
        Http::fake([
            'https://example.com/' => $this->page('<link rel="icon" href="/big.png">'),
            'https://example.com/big.png' => Http::response($this->png().str_repeat('0', LogoImage::MAX_BYTES), 200, ['Content-Type' => 'image/png']),
            'https://example.com/apple-touch-icon.png' => Http::response('no', 404),
        ]);

        $this->assertSame(IconFetch::NoIcon, $this->fetch());
    }

    public function test_only_the_first_few_icons_are_tried(): void
    {
        $links = implode('', array_map(fn (int $i) => "<link rel=\"icon\" href=\"/i{$i}.png\">", range(1, 12)));

        Http::fake(['https://example.com/' => $this->page($links), '*' => Http::response('no', 404)]);

        $this->assertSame(IconFetch::NoIcon, $this->fetch());
        // The page, three of its icons and the default one.
        Http::assertSentCount(5);
    }

    // --- The gate: checked when the fetch is made, with nothing sent while it is closed (ADR 0007) ---

    public function test_nothing_is_sent_until_the_instance_admin_and_the_owner_have_both_said_yes(): void
    {
        HouseholdConnection::query()->delete();

        $this->assertSame(IconFetch::NotAllowed, $this->fetch());

        $this->switchOn();
        app(Connections::class)->makeUnavailable(Connection::WebsiteIcon);

        $this->assertSame(IconFetch::NotAllowed, $this->fetch());

        Http::assertNothingSent();
        $this->assertSame([], $this->dns->asked);
    }

    public function test_an_owners_consent_to_an_older_disclosure_does_not_count(): void
    {
        HouseholdConnection::query()->update(['confirmed_version' => 0]);

        $this->assertSame(IconFetch::NotAllowed, $this->fetch());

        Http::assertNothingSent();
    }

    public function test_the_household_of_the_subscription_is_the_one_asked(): void
    {
        $other = Household::factory()->create();
        app(SeedCategories::class)->handle($other, 'en');
        $member = Member::factory()->create(['household_id' => $other->id]);

        $foreign = Subscription::factory()->create(['household_id' => $other->id, 'holder_id' => $member->id, 'category_id' => $other->fallbackCategory()->id, 'url' => 'https://example.com']);

        // The other Household never switched it on, whatever this one did.
        $this->assertSame(IconFetch::NotAllowed, app(WebsiteIconFetcher::class)->fetch($foreign));

        Http::assertNothingSent();
    }

    // --- Server-side request forgery: no request may reach anything but the public internet ---

    /**
     * @return array<string, array{?string}>
     */
    public static function addressesThatMustNeverBeAsked(): array
    {
        return array_map(fn (?string $address) => [$address], [
            'none' => null,
            'blank' => '  ',
            'not an address' => 'netflix',
            'file' => 'file:///etc/passwd',
            'ftp' => 'ftp://example.com/',
            'gopher' => 'gopher://example.com/',
            'javascript' => 'javascript:alert(1)',
            'credentials' => 'https://user:pass@example.com/',
            'a user name alone' => 'https://user@example.com/',
            'an unusual port' => 'https://example.com:8443/',
            'a port of another service' => 'http://example.com:6379/',
            'localhost' => 'http://localhost/',
            'a name without a dot' => 'http://intranet/',
            'loopback' => 'http://127.0.0.1/',
            'loopback, short' => 'http://127.1/',
            'loopback, as a number' => 'http://2130706433/',
            'loopback, in hex' => 'http://0x7f000001/',
            'loopback, in octal' => 'http://0177.0.0.1/',
            'this host' => 'http://0.0.0.0/',
            'ipv6 loopback' => 'http://[::1]/',
            'ipv4-mapped ipv6' => 'http://[::ffff:127.0.0.1]/',
            'private network' => 'http://192.168.1.10/',
            'another private network' => 'http://10.0.0.5:80/',
            'cloud metadata' => 'http://169.254.169.254/latest/meta-data/',
            'a name that points at a private address' => 'http://private.example/',
            'a name that points at the cloud metadata address' => 'http://metadata.example/',
            'a name that points at loopback over ipv6' => 'http://six.example/',
            'a name with one public and one private answer' => 'http://mixed.example/',
            'a name that does not resolve' => 'http://nowhere.example/',
            'a very long address' => 'https://example.com/'.str_repeat('a', 3000),
        ]);
    }

    #[DataProvider('addressesThatMustNeverBeAsked')]
    public function test_an_address_that_leads_anywhere_but_the_public_internet_is_never_asked(?string $address): void
    {
        $this->dns->hosts += [
            'private.example' => ['10.1.2.3'],
            'metadata.example' => ['169.254.169.254'],
            'six.example' => ['::1'],
            'mixed.example' => ['93.184.216.34', '192.168.0.9'],
        ];

        Http::fake();

        $this->assertSame(IconFetch::NoAddress, $this->fetch($address));

        Http::assertNothingSent();
    }

    public function test_a_redirect_to_a_private_address_is_not_followed(): void
    {
        $this->dns->hosts['internal.example'] = ['10.0.0.8'];

        Http::fake([
            'https://example.com/' => Http::response('', 302, ['Location' => 'http://internal.example/admin']),
            'https://example.com/apple-touch-icon.png' => Http::response('', 301, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            '*' => Http::response('secret', 200),
        ]);

        $this->assertSame(IconFetch::NoIcon, $this->fetch());

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'internal.example') || str_contains($request->url(), '169.254.169.254'));
        Http::assertSentCount(2);
    }

    public function test_a_redirect_to_another_scheme_or_a_port_of_another_service_is_not_followed(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('', 302, ['Location' => 'file:///etc/passwd']),
            'https://example.com/apple-touch-icon.png' => Http::response('', 302, ['Location' => 'http://example.com:9200/_cat/indices']),
        ]);

        $this->assertSame(IconFetch::NoIcon, $this->fetch());

        Http::assertSentCount(2);
    }

    public function test_the_icons_a_page_names_are_checked_like_any_other_address(): void
    {
        $this->dns->hosts['intranet.example'] = ['172.16.0.4'];

        Http::fake([
            'https://example.com/' => $this->page('
                <link rel="apple-touch-icon" href="http://intranet.example/icon.png">
                <link rel="icon" href="http://127.0.0.1/icon.png">
                <link rel="icon" href="http://localhost/icon.png">
                <link rel="icon" href="file:///etc/passwd">
                <link rel="icon" href="data:image/png;base64,AAAA">'),
            'https://example.com/apple-touch-icon.png' => Http::response('no', 404),
        ]);

        $this->assertSame(IconFetch::NoIcon, $this->fetch());

        Http::assertSentCount(2);
    }

    public function test_an_icon_may_live_on_another_public_server(): void
    {
        Http::fake([
            'https://example.com/' => $this->page('<link rel="icon" href="https://cdn.example.net/i.png">'),
            'https://cdn.example.net/i.png' => $this->picture(),
        ]);

        $this->assertSame(IconFetch::Saved, $this->fetch());
    }

    public function test_a_redirect_that_never_ends_stops(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://example.com/again'])]);

        $this->assertSame(IconFetch::NoIcon, $this->fetch());

        // The front page and the default icon, each followed three times and then given up on.
        Http::assertSentCount(8);
    }

    public function test_a_failed_fetch_is_logged_without_the_address(): void
    {
        $messages = [];
        Log::listen(function ($event) use (&$messages) {
            $messages[] = $event->message.json_encode($event->context);
        });

        Http::fake(fn () => throw new \RuntimeException('boom'));

        $this->fetch('https://example.com/secret-path');

        $this->assertStringNotContainsString('secret-path', implode(' ', $messages));
        $this->assertStringNotContainsString('example.com', implode(' ', $messages));
    }

    public function test_the_connection_is_pinned_to_every_address_that_was_checked(): void
    {
        $fetcher = app(WebsiteIconFetcher::class);
        $pin = new \ReflectionMethod($fetcher, 'pin');

        $options = $pin->invoke($fetcher, ['url' => 'https://example.com/', 'site' => 'https://example.com', 'host' => 'example.com', 'port' => 443, 'ips' => ['93.184.216.34', '2606:2800:220:1::1']]);

        // Whatever the name resolves to later, the connection goes to what was checked.
        $this->assertSame([CURLOPT_RESOLVE => ['example.com:443:93.184.216.34,[2606:2800:220:1::1]']], $options);
    }
}
