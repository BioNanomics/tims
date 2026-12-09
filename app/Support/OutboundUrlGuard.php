<?php

namespace App\Support;

use Closure;
use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Decides whether the server may fetch a user-supplied URL.
 *
 * Callers must pin the request to the returned address with CURLOPT_RESOLVE, which only works
 * on Guzzle's curl handler (see ProductScraperService::fetch).
 *
 * Vendor websites and product links are typed in by users, and anyone can create a
 * location and a local vendor. Without this check a user could make the server fetch
 * internal addresses (localhost, the cloud metadata service at 169.254.169.254, other
 * containers on a private network) and read the response back: server-side request
 * forgery (SSRF).
 *
 * check() allows only http/https, resolves the host and refuses it unless every address
 * it resolves to is public. It returns the address it checked so the caller can pin the
 * connection to it (CURLOPT_RESOLVE); otherwise a second DNS lookup at request time could
 * return a different, internal address (DNS rebinding).
 */
class OutboundUrlGuard
{
    /**
     * Ranges refused on top of PHP's private/reserved filter and IpUtils::PRIVATE_SUBNETS.
     */
    private const EXTRA_BLOCKED_RANGES = [
        '100.64.0.0/10',   // Carrier-grade NAT (RFC 6598)
        '192.0.0.0/24',    // IETF protocol assignments (RFC 6890)
        '192.0.2.0/24',    // Documentation (TEST-NET-1)
        '198.18.0.0/15',   // Benchmarking (RFC 2544)
        '198.51.100.0/24', // Documentation (TEST-NET-2)
        '203.0.113.0/24',  // Documentation (TEST-NET-3)
        '224.0.0.0/4',     // Multicast
        '::/96',           // IPv4-compatible IPv6 (deprecated), also covers :: and ::1
        '64:ff9b::/96',    // NAT64: can embed any IPv4 address, including private ones
        '64:ff9b:1::/48',  // Local-use NAT64
        '2001::/32',       // Teredo
        '2001:db8::/32',   // Documentation
        '2002::/16',       // 6to4: can embed any IPv4 address, including private ones
        'ff00::/8',        // Multicast
    ];

    /** @var Closure(string): list<string> */
    private Closure $resolver;

    /**
     * @param  (callable(string): list<string>)|null  $resolver  Returns every IP a host resolves to.
     *                                                           Tests pass a fake to avoid real DNS.
     */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver !== null
            ? Closure::fromCallable($resolver)
            : Closure::fromCallable([self::class, 'resolveHost']);
    }

    /**
     * @return array{host: string, port: int, ip: string}
     *
     * @throws BlockedUrlException
     */
    public function check(string $url): array
    {
        // Parse with Guzzle's Uri, the same parser the HTTP client uses to send the request,
        // so the host checked here is the host the request (and the pin) goes to.
        try {
            $uri = new Uri($url);
        } catch (InvalidArgumentException) {
            throw new BlockedUrlException('The link is not a valid URL.');
        }

        $scheme = strtolower($uri->getScheme());
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new BlockedUrlException('Only http and https links can be fetched.');
        }

        $host = $uri->getHost();
        if ($host === '') {
            throw new BlockedUrlException('The link has no host.');
        }

        // Uri keeps the brackets around IPv6 literals: [::1]
        $bareHost = trim($host, '[]');
        // getPort() is null when the URL uses the scheme's default port
        $port = $uri->getPort() ?? ($scheme === 'https' ? 443 : 80);

        $ips = filter_var($bareHost, FILTER_VALIDATE_IP) !== false
            ? [$bareHost]
            : ($this->resolver)($bareHost);

        if ($ips === []) {
            throw new BlockedUrlException('The link\'s host could not be resolved.');
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new BlockedUrlException('The link points to a private or internal address.');
            }
        }

        return ['host' => $bareHost, 'port' => (int) $port, 'ip' => $ips[0]];
    }

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        return ! IpUtils::checkIp($ip, [...IpUtils::PRIVATE_SUBNETS, ...self::EXTRA_BLOCKED_RANGES]);
    }

    /**
     * Every IPv4 and IPv6 address the host resolves to. gethostbynamel goes through the
     * system resolver, so /etc/hosts entries (localhost) and numeric forms such as
     * "2130706433" resolve the way curl would resolve them.
     *
     * @return list<string>
     */
    public static function resolveHost(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];

        $aaaa = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($aaaa as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
