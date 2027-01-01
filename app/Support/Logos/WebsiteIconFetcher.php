<?php

namespace App\Support\Logos;

use App\Actions\Subscriptions\SubscriptionLogos;
use App\Enums\Connection;
use App\Enums\IconFetch;
use App\Exceptions\LogoException;
use App\Models\Subscription;
use App\Models\SubscriptionLogo;
use App\Support\Connections;
use DOMDocument;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Asks the website of a Subscription for its icon and makes it the Subscription's logo.
 *
 * This is a Connection that carries Household data: the site's name goes to that site. So the Household's Owner must have
 * switched it on and the Instance Admin must still allow it, and that is checked here, when the fetch is made, not when
 * someone asked (ADR 0007).
 *
 * What is sent is as little as it can be: a plain GET for the site's front page and for the icon files it names, with a
 * generic User-Agent, no cookies, no login, no referrer, and never the path of the Subscription's address, only the site.
 *
 * The address comes from a person and the site is not trusted, so this is built against server-side request forgery:
 * only http and https on their usual ports, no credentials in the address, and every address a name resolves to (and
 * every redirect's, each one asked again) must be on the public internet (PublicAddress). The connection is then
 * pinned to the address that was checked, so that the name cannot resolve somewhere else a moment later. Time, redirects
 * and bytes are all limited. Whatever comes back is only ever decoded by LogoImage. A failure of any kind ends as
 * IconFetch::NoIcon and never reaches the page (ADR 0024).
 */
class WebsiteIconFetcher
{
    private const USER_AGENT = 'Abonemen';

    private const CONNECT_SECONDS = 3;

    private const REQUEST_SECONDS = 5;

    /** The whole fetch, all requests together. */
    private const TOTAL_SECONDS = 15;

    private const MAX_REDIRECTS = 3;

    /** How much of a front page is read to find its icons. */
    private const MAX_PAGE_BYTES = 256 * 1024;

    /** How many icon files are tried, best first. */
    private const MAX_ICONS = 4;

    public function __construct(
        private Connections $connections,
        private ResolvesHosts $resolver,
        private SubscriptionLogos $logos,
    ) {
        //
    }

    public function fetch(Subscription $subscription): IconFetch
    {
        if (! $this->connections->allows(Connection::WebsiteIcon, $subscription->household)) {
            return IconFetch::NotAllowed;
        }

        $site = $this->site((string) $subscription->url);

        if ($site === null) {
            return IconFetch::NoAddress;
        }

        try {
            $deadline = microtime(true) + self::TOTAL_SECONDS;

            foreach ($this->candidates($site, $deadline) as $icon) {
                $picture = $this->get($icon, 'image/png,image/jpeg,image/webp;q=0.9,image/*;q=0.5', LogoImage::MAX_BYTES, $deadline);

                if ($picture === null) {
                    continue;
                }

                try {
                    $this->logos->set($subscription, $picture['body'], SubscriptionLogo::WEBSITE);
                } catch (LogoException) {
                    continue;
                }

                return IconFetch::Saved;
            }
        } catch (Throwable $exception) {
            // Never the address: it is Household data. Only that it failed, and why in a word.
            Log::notice('A website icon could not be fetched.', ['subscription_id' => $subscription->getKey(), 'error' => class_basename($exception)]);
        }

        return IconFetch::NoIcon;
    }

    /**
     * The site of an address, as "https://example.com": the address without its path, and nothing else. Null when it is not
     * an address this may ask.
     */
    public function site(string $address): ?string
    {
        $target = $this->target(trim($address));

        return $target === null ? null : $target['site'];
    }

    /**
     * The icon files to try, best first: the ones the front page names, then the one apps look for by default.
     *
     * @return list<string>
     */
    private function candidates(string $site, float $deadline): array
    {
        $icons = [];
        $page = $this->get($site.'/', 'text/html,application/xhtml+xml;q=0.9', self::MAX_PAGE_BYTES, $deadline);

        if ($page !== null) {
            $icons = $this->iconsNamedBy($page['body'], $page['url']);
        }

        $default = $site.'/apple-touch-icon.png';

        return array_slice(array_values(array_unique([...array_slice($icons, 0, self::MAX_ICONS - 1), $default])), 0, self::MAX_ICONS);
    }

    /**
     * The addresses of the icons a front page links, the apple-touch-icon and the largest first. Icons that are not pictures
     * this can read (SVG, ICO) are left out.
     *
     * @return list<string>
     */
    private function iconsNamedBy(string $html, string $pageUrl): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $found = [];

        foreach ($document->getElementsByTagName('link') as $link) {
            $relations = preg_split('/\s+/', strtolower(trim($link->getAttribute('rel')))) ?: [];
            $touch = (bool) array_filter($relations, fn (string $relation) => str_starts_with($relation, 'apple-touch-icon'));

            if (! $touch && ! in_array('icon', $relations, true)) {
                continue;
            }

            $url = $this->absolute($pageUrl, $link->getAttribute('href'));
            $path = strtolower((string) parse_url((string) $url, PHP_URL_PATH));

            if ($url === null || str_ends_with($path, '.svg') || str_ends_with($path, '.ico')) {
                continue;
            }

            preg_match_all('/(\d+)x(\d+)/', strtolower($link->getAttribute('sizes')), $sizes);

            $found[$url] = max(0, ...array_map('intval', $sizes[1] ?: [0])) + ($touch ? 10000 : 0);
        }

        arsort($found);

        return array_keys($found);
    }

    /**
     * Get a page or file, following a few redirects, with every step checked. Null when anything is not as it should be.
     *
     * @return array{body: string, url: string}|null
     */
    private function get(string $url, string $accept, int $limit, float $deadline): ?array
    {
        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            $seconds = (int) floor($deadline - microtime(true));
            $target = $this->target($url);

            if ($seconds < 1 || $target === null) {
                return null;
            }

            try {
                $response = $this->request($target, $accept, $limit, min(self::REQUEST_SECONDS, $seconds));
            } catch (Throwable) {
                // Too large, unreachable, a bad certificate: the site gave nothing usable.
                return null;
            }

            if ($response->redirect()) {
                $next = $this->absolute($target['url'], $response->header('Location'));

                if ($next === null) {
                    return null;
                }

                $url = $next;

                continue;
            }

            if (! $response->successful() || strlen($response->body()) > $limit) {
                return null;
            }

            return ['body' => $response->body(), 'url' => $target['url']];
        }

        return null;
    }

    /**
     * @param  array{url: string, site: string, host: string, port: int, ips: list<string>}  $target
     */
    private function request(array $target, string $accept, int $limit, int $seconds): Response
    {
        $options = [
            // Stop a download that is too large as soon as it is known, not after it has all arrived.
            'on_headers' => function (ResponseInterface $response) use ($limit): void {
                if ((int) $response->getHeaderLine('Content-Length') > $limit) {
                    throw new RuntimeException('The answer is too large.');
                }
            },
            'progress' => function (int|float $total, int|float $downloaded) use ($limit): void {
                if ($downloaded > $limit) {
                    throw new RuntimeException('The answer is too large.');
                }
            },
        ];

        $options['curl'] = $this->pin($target);

        return Http::withHeaders(['User-Agent' => self::USER_AGENT, 'Accept' => $accept])
            ->withoutRedirecting()
            ->connectTimeout(self::CONNECT_SECONDS)
            ->timeout($seconds)
            ->withOptions($options)
            ->get($target['url']);
    }

    /**
     * The cURL option that makes the connection go to the addresses that were checked, whatever the name resolves to by
     * now. Without it the name could resolve somewhere private between the check and the connection (DNS rebinding), so a
     * server whose PHP has no cURL refuses to fetch rather than fetch unpinned.
     *
     * @param  array{url: string, site: string, host: string, port: int, ips: list<string>}  $target
     * @return array<int, list<string>>
     */
    private function pin(array $target): array
    {
        if (! defined('CURLOPT_RESOLVE')) {
            throw new RuntimeException('Pinning the address needs the PHP cURL extension.');
        }

        $addresses = array_map(fn (string $ip) => str_contains($ip, ':') ? '['.$ip.']' : $ip, $target['ips']);

        return [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:".implode(',', $addresses)]];
    }

    /**
     * Check an address and where it leads. Null unless it is http or https on a usual port, has a real host name (or a public
     * IPv4 address), carries no credentials and every address its name resolves to is public.
     *
     * @return array{url: string, site: string, host: string, port: int, ips: list<string>}|null
     */
    private function target(string $address): ?array
    {
        $parts = strlen($address) <= 2048 ? parse_url($address) : false;

        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $this->asciiHost((string) ($parts['host'] ?? ''));
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        if (! in_array($scheme, ['http', 'https'], true) || $host === null || ! in_array($port, [80, 443], true)) {
            return null;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? [$host] : $this->resolver->addresses($host);

        // One private answer among public ones is enough to refuse: it could be the one that is used.
        if ($addresses === [] || array_filter($addresses, fn (string $ip) => ! PublicAddress::isPublic($ip)) !== []) {
            return null;
        }

        $site = $scheme.'://'.$host.(isset($parts['port']) ? ':'.$port : '');

        return [
            'url' => $site.($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : ''),
            'site' => $site,
            'host' => $host,
            'port' => $port,
            'ips' => $addresses,
        ];
    }

    /**
     * A plain host name made of letters, digits and hyphens with at least one dot and a last part that is not a number, or a
     * dotted IPv4 address. That refuses "localhost", "intranet", "127.1", "2130706433" and bracketed IPv6, all of which some
     * software reads as an address nobody meant.
     */
    private function asciiHost(string $host): ?string
    {
        $host = strtolower(rtrim($host, '.'));

        if ($host !== '' && ! preg_match('/^[\x00-\x7F]+$/', $host)) {
            $host = function_exists('idn_to_ascii') ? strtolower((string) idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46)) : '';
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $host;
        }

        $name = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$/';

        return preg_match($name, $host) ? $host : null;
    }

    /**
     * Turn a link found in a page or in a redirect into a whole address, relative to the address it was found at.
     */
    private function absolute(string $base, string $link): ?string
    {
        $link = trim($link);
        $from = parse_url($base);

        if ($link === '' || $link[0] === '#' || ! is_array($from) || ! isset($from['scheme'], $from['host'])) {
            return null;
        }

        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $link)) {
            return $link;
        }

        $root = $from['scheme'].'://'.$from['host'].(isset($from['port']) ? ':'.$from['port'] : '');

        if (str_starts_with($link, '//')) {
            return $from['scheme'].':'.$link;
        }

        [$path, $query] = array_pad(explode('?', $link, 2), 2, null);

        if ($path === '') {
            $path = $from['path'] ?? '/';
        } elseif ($path[0] !== '/') {
            $path = preg_replace('~[^/]*$~', '', $from['path'] ?? '/').$path;
        }

        $kept = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($kept);
            } elseif ($segment !== '.') {
                $kept[] = $segment;
            }
        }

        $path = implode('/', $kept);

        return $root.($path === '' || $path[0] !== '/' ? '/' : '').$path.($query === null ? '' : '?'.$query);
    }
}
