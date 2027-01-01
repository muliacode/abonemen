<?php

namespace App\Support\Oidc;

use App\Exceptions\OidcException;
use App\Support\Logos\PublicAddress;
use App\Support\Logos\ResolvesHosts;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Every request the platform makes to the OIDC provider goes through here, and nothing else talks to it (ADR 0028).
 *
 * The provider's address is typed by an Instance Admin and the addresses in its discovery document are not ours, so this is
 * built against server-side request forgery like the website icon fetch (ADR 0024): https only, no credentials in the address,
 * a plain host name, and every address the name resolves to is checked, then the connection is pinned to the addresses that
 * were checked so that the name cannot resolve elsewhere a moment later. Redirects are not followed, time and size are limited,
 * and a generic User-Agent is sent with no cookies.
 *
 * One difference from the icon fetch: a household or office often runs its own provider, so a provider on a private network
 * (10.x, 172.16.x, 192.168.x, Tailscale's 100.64.x, or fc00::/7) is allowed, and then its other endpoints may be too. A
 * provider on the public internet may not point the platform at a private address, and nothing may point it at this machine,
 * the link-local cloud metadata address or any other special range.
 */
class OidcHttp
{
    private const USER_AGENT = 'Abonemen';

    private const CONNECT_SECONDS = 3;

    private const REQUEST_SECONDS = 8;

    /** Discovery documents and key sets are small. A larger answer is not one. */
    private const MAX_BYTES = 256 * 1024;

    public function __construct(private ResolvesHosts $resolver)
    {
        //
    }

    /**
     * The address of a provider's issuer as it may be typed: https, a plain host name, no credentials, query or fragment.
     * Says what is wrong in a sentence, or null when it is fine. Makes no request and looks nothing up.
     */
    public static function problemWithIssuer(string $issuer): ?string
    {
        $parts = strlen($issuer) <= 2048 ? parse_url($issuer) : false;

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || PublicAddress::plainHost((string) ($parts['host'] ?? '')) === null) {
            return __('Enter the web address of your provider, starting with https://');
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return __('Enter the address without a user name, question mark or #.');
        }

        return null;
    }

    /**
     * Whether the provider sits on a private network, after checking that the address is one this may ask at all.
     *
     * @throws OidcException
     */
    public function isInternal(string $issuer): bool
    {
        $addresses = $this->target($issuer, true)['ips'];

        // Only a provider none of whose addresses is public is on a private network. One that has a public address too is judged
        // as a public one, so that its other addresses are refused, and a name cannot borrow private reach by adding a record.
        return array_filter($addresses, fn (string $ip) => PublicAddress::isPublic($ip)) === [];
    }

    /**
     * Ask for a JSON document.
     *
     * @param  array<string, string>  $headers
     * @return array<mixed>
     *
     * @throws OidcException
     */
    public function get(string $url, bool $internal, array $headers = []): array
    {
        return $this->send('get', $url, $internal, $headers);
    }

    /**
     * Send a form and read the JSON answer: the exchange of the code for tokens.
     *
     * @param  array<string, string>  $form
     * @param  array{0: string, 1: string}|null  $basic  The client's id and secret, for the provider that wants them in a header.
     * @return array<mixed>
     *
     * @throws OidcException
     */
    public function postForm(string $url, bool $internal, array $form, #[SensitiveParameter] ?array $basic = null): array
    {
        return $this->send('post', $url, $internal, [], $form, $basic);
    }

    /**
     * Whether an address is an https address a person's browser may be sent to. Asks nothing: the provider's own login page is
     * where the browser goes, and the platform never makes that request.
     */
    public static function isBrowserAddress(string $url): bool
    {
        $parts = strlen($url) <= 2048 ? parse_url($url) : false;

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && PublicAddress::plainHost((string) ($parts['host'] ?? '')) !== null
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['fragment']);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>|null  $form
     * @param  array{0: string, 1: string}|null  $basic
     * @return array<mixed>
     */
    private function send(string $method, string $url, bool $internal, array $headers, ?array $form = null, #[SensitiveParameter] ?array $basic = null): array
    {
        $target = $this->target($url, $internal);

        $request = Http::withHeaders([...$headers, 'User-Agent' => self::USER_AGENT, 'Accept' => 'application/json'])
            ->withoutRedirecting()
            ->connectTimeout(self::CONNECT_SECONDS)
            ->timeout(self::REQUEST_SECONDS)
            ->withOptions([
                'on_headers' => function (ResponseInterface $response): void {
                    if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                        throw new RuntimeException('The answer is too large.');
                    }
                },
                'progress' => function (int|float $total, int|float $downloaded): void {
                    if ($downloaded > self::MAX_BYTES) {
                        throw new RuntimeException('The answer is too large.');
                    }
                },
                'curl' => PublicAddress::pinnedTo($target['host'], $target['port'], $target['ips']),
            ]);

        if ($basic !== null) {
            $request = $request->withBasicAuth(rawurlencode($basic[0]), rawurlencode($basic[1]));
        }

        try {
            $response = $method === 'post' ? $request->asForm()->post($target['url'], $form) : $request->get($target['url']);
        } catch (Throwable) {
            // Not reachable, too large, a bad certificate, no cURL to pin with: the provider gave nothing usable.
            throw OidcException::unreachable();
        }

        // A redirect is not followed: it could lead anywhere. An error answer is never shown, it may hold more than it should.
        if (! $response->successful() || strlen($response->body()) > self::MAX_BYTES) {
            throw OidcException::badAnswer();
        }

        $json = $response->json();

        if (! is_array($json) || array_is_list($json) && $json !== []) {
            throw OidcException::badAnswer();
        }

        return $json;
    }

    /**
     * Check an address and where it leads: https, a plain host name or an IPv4 address, no credentials, and every address it
     * resolves to allowed. One that is not allowed among allowed ones is enough to refuse: it could be the one that is used.
     *
     * @return array{url: string, host: string, port: int, ips: list<string>}
     *
     * @throws OidcException
     */
    private function target(string $url, bool $internal): array
    {
        $parts = strlen($url) <= 2048 ? parse_url($url) : false;

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            throw OidcException::unsafeAddress();
        }

        $host = PublicAddress::plainHost((string) ($parts['host'] ?? ''));
        $port = $parts['port'] ?? 443;

        if ($host === null) {
            throw OidcException::unsafeAddress();
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? [$host] : $this->resolver->addresses($host);

        if ($addresses === []) {
            throw OidcException::unreachable();
        }

        foreach ($addresses as $ip) {
            if (! PublicAddress::isPublic($ip) && ! ($internal && PublicAddress::isPrivateNetwork($ip))) {
                throw OidcException::unsafeAddress();
            }
        }

        return [
            'url' => 'https://'.$host.(isset($parts['port']) ? ':'.$port : '').($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : ''),
            'host' => $host,
            'port' => $port,
            'ips' => $addresses,
        ];
    }
}
