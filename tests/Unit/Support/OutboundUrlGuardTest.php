<?php

namespace Tests\Unit\Support;

use App\Support\BlockedUrlException;
use App\Support\OutboundUrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OutboundUrlGuardTest extends TestCase
{
    private const DNS = [
        'vendor.example' => ['93.184.216.34'],
        'localhost' => ['127.0.0.1'],
        '2130706433' => ['127.0.0.1'],          // decimal form of 127.0.0.1
        'internal.example' => ['10.0.0.5'],
        'v6-internal.example' => ['fd00::1'],
        'mixed.example' => ['93.184.216.34', '10.0.0.1'],
    ];

    private function guard(): OutboundUrlGuard
    {
        return new OutboundUrlGuard(fn (string $host) => self::DNS[$host] ?? []);
    }

    public function test_allows_public_https_url_and_returns_the_address_to_pin(): void
    {
        $target = $this->guard()->check('https://vendor.example/products/widget');

        $this->assertSame(['host' => 'vendor.example', 'port' => 443, 'ip' => '93.184.216.34'], $target);
    }

    public function test_uses_explicit_port(): void
    {
        $target = $this->guard()->check('http://vendor.example:8080/item');

        $this->assertSame(8080, $target['port']);
    }

    public static function blockedUrls(): array
    {
        return [
            'localhost by name' => ['http://localhost/'],
            'loopback literal' => ['http://127.0.0.1:9000/'],
            'loopback in decimal form' => ['http://2130706433/'],
            'cloud metadata service' => ['http://169.254.169.254/latest/meta-data/'],
            'private 10.x' => ['http://10.1.2.3/'],
            'private 172.16.x' => ['http://172.16.0.10/'],
            'private 192.168.x' => ['http://192.168.1.1/'],
            'carrier-grade NAT' => ['http://100.64.0.1/'],
            'unspecified 0.0.0.0' => ['http://0.0.0.0/'],
            'IPv6 loopback' => ['http://[::1]/'],
            'IPv4-mapped IPv6 loopback' => ['http://[::ffff:127.0.0.1]/'],
            'IPv6 link-local' => ['http://[fe80::1]/'],
            'IPv6 unique local' => ['http://[fd00::1]/'],
            'NAT64-embedded private IPv4' => ['http://[64:ff9b::a00:1]/'],
            '6to4-embedded loopback' => ['http://[2002:7f00:1::]/'],
            'hostname resolving to private IPv4' => ['https://internal.example/'],
            'hostname resolving to private IPv6' => ['https://v6-internal.example/'],
            'hostname with one private address among public ones' => ['https://mixed.example/'],
            'unresolvable hostname' => ['https://no-such-host.example/'],
            'file scheme' => ['file:///etc/passwd'],
            'ftp scheme' => ['ftp://vendor.example/file'],
            'gopher scheme' => ['gopher://vendor.example/'],
            'no host' => ['http:///path'],
        ];
    }

    #[DataProvider('blockedUrls')]
    public function test_blocks_non_public_targets(string $url): void
    {
        $this->expectException(BlockedUrlException::class);

        $this->guard()->check($url);
    }

    public function test_public_ip_classification(): void
    {
        $this->assertTrue(OutboundUrlGuard::isPublicIp('93.184.216.34'));
        $this->assertTrue(OutboundUrlGuard::isPublicIp('2606:2800:220:1:248:1893:25c8:1946'));
        $this->assertFalse(OutboundUrlGuard::isPublicIp('169.254.169.254'));
        $this->assertFalse(OutboundUrlGuard::isPublicIp('::1'));
        $this->assertFalse(OutboundUrlGuard::isPublicIp('not-an-ip'));
    }
}
