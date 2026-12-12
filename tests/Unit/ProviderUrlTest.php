<?php

declare(strict_types=1);

namespace IndianOpinion\CommentDraftReplies\Tests\Unit;

use IndianOpinion\CommentDraftReplies\Generation\ProviderUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProviderUrlTest extends TestCase
{
    protected function setUp(): void
    {
        ProviderUrl::$resolver = static fn (string $host): array => match ($host) {
            'internal.example.com' => ['93.184.216.34', '10.1.2.3'],
            'metadata.example.com' => ['169.254.169.254'],
            'api.example.com' => ['93.184.216.34'],
            default => [],
        };
    }

    protected function tearDown(): void
    {
        ProviderUrl::$resolver = null;
    }

    /** @return array<string, array{0:string,1:?string}> */
    public static function urls(): array
    {
        return [
            'public name' => ['https://openrouter.ai/api/v1', null],
            'public name, resolved' => ['https://api.example.com/v1', null],
            'public v4' => ['https://93.184.216.34/v1', null],
            'public v6' => ['https://[2606:4700:4700::1111]/v1', null],
            'loopback' => ['https://127.0.0.1:8956/x', 'local_host'],
            'loopback other' => ['https://127.0.0.2/x', 'local_host'],
            'localhost' => ['https://localhost/x', 'local_host'],
            'localhost dot' => ['https://localhost./x', 'local_host'],
            'sub localhost' => ['https://api.localhost/x', 'local_host'],
            'private 10' => ['https://10.0.0.5/x', 'local_host'],
            'private 172' => ['https://172.16.4.1/x', 'local_host'],
            'private 192' => ['https://192.168.1.1/x', 'local_host'],
            'link-local' => ['https://169.254.169.254/latest', 'local_host'],
            'shared 100.64' => ['https://100.64.0.1/x', 'local_host'],
            'zero' => ['https://0.0.0.0/x', 'local_host'],
            'v6 loopback' => ['https://[::1]/x', 'local_host'],
            'v6 unique local' => ['https://[fd00::1]/x', 'local_host'],
            'v6 link-local' => ['https://[fe80::1]/x', 'local_host'],
            'v4-mapped loopback' => ['https://[::ffff:127.0.0.1]/x', 'local_host'],
            'name to private' => ['https://internal.example.com/v1', 'local_dns'],
            'name to metadata' => ['https://metadata.example.com/v1', 'local_dns'],
            'no host' => ['https:///x', 'local_host'],
        ];
    }

    #[DataProvider('urls')]
    public function testUnsafeReason(string $url, ?string $expected): void
    {
        self::assertSame($expected, ProviderUrl::unsafeReason($url));
    }

    public function testNoLookupWhenResolveIsOff(): void
    {
        ProviderUrl::$resolver = static function (string $host): array {
            throw new \LogicException('no lookup expected for ' . $host);
        };
        self::assertNull(ProviderUrl::unsafeReason('https://internal.example.com/v1', false));
        self::assertSame('local_host', ProviderUrl::unsafeReason('https://10.0.0.5/v1', false));
    }
}
