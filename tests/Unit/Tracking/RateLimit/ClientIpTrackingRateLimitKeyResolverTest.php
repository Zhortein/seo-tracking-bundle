<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Unit\Tracking\RateLimit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Zhortein\SeoTrackingBundle\Tracking\RateLimit\ClientIpTrackingRateLimitKeyResolver;
use Zhortein\SeoTrackingBundle\Tracking\RateLimit\TrackingEndpoint;

final class ClientIpTrackingRateLimitKeyResolverTest extends TestCase
{
    public function testItReturnsAStableHashKeyedByTheSecretInsteadOfTheRawClientIp(): void
    {
        $request = new Request(server: ['REMOTE_ADDR' => '203.0.113.42']);
        $resolver = new ClientIpTrackingRateLimitKeyResolver('application-secret');

        $key = $resolver->resolve($request, TrackingEndpoint::CREATION);

        self::assertSame(hash_hmac('sha256', '203.0.113.42', 'application-secret'), $key);
        self::assertStringNotContainsString('203.0.113.42', $key);
        self::assertSame($key, $resolver->resolve($request, TrackingEndpoint::CLOSURE));
    }

    public function testTheAddressesOfAnIpv6NetworkShareAKey(): void
    {
        $resolver = new ClientIpTrackingRateLimitKeyResolver('application-secret');
        $key = static fn (string $address): string => $resolver->resolve(
            new Request(server: ['REMOTE_ADDR' => $address]),
            TrackingEndpoint::CREATION,
        );

        self::assertSame($key('2001:db8::1'), $key('2001:db8::ffff:1'));
        self::assertNotSame($key('2001:db8::1'), $key('2001:db8:0:1::1'));
    }

    public function testAnAddressThatIsNotAnIpKeepsItsOwnKey(): void
    {
        // REMOTE_ADDR may not be an IP, as for a client connected through a unix socket.
        $key = (new ClientIpTrackingRateLimitKeyResolver())->resolve(
            new Request(server: ['REMOTE_ADDR' => '@']),
            TrackingEndpoint::CREATION,
        );

        self::assertSame(hash('sha256', '@'), $key);
    }

    public function testRequestsWithoutAResolvedClientIpShareAnExplicitFallbackKey(): void
    {
        $key = (new ClientIpTrackingRateLimitKeyResolver())->resolve(
            new Request(),
            TrackingEndpoint::CREATION,
        );

        self::assertSame(hash('sha256', 'unknown'), $key);
    }
}
