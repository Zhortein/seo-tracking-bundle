<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tracking\RateLimit;

use Symfony\Component\HttpFoundation\Request;

final class ClientIpTrackingRateLimitKeyResolver implements TrackingRateLimitKeyResolverInterface
{
    /**
     * @param string|null $secret keeps the address from being found again by hashing every possible one
     */
    public function __construct(private readonly ?string $secret = null)
    {
    }

    public function resolve(Request $request, TrackingEndpoint $endpoint): string
    {
        $address = $request->getClientIp() ?? 'unknown';

        return null === $this->secret ? hash('sha256', $address) : hash_hmac('sha256', $address, $this->secret);
    }
}
