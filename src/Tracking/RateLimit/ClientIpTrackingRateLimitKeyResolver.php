<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tracking\RateLimit;

use Symfony\Component\HttpFoundation\IpUtils;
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
        $client = $request->getClientIp() ?? 'unknown';
        // An IPv6 client commonly holds a whole /64 network, whose addresses would each count apart.
        if (false !== filter_var($client, \FILTER_VALIDATE_IP)) {
            $client = IpUtils::anonymize($client, v4Bytes: 0, v6Bytes: 8);
        }

        return null === $this->secret ? hash('sha256', $client) : hash_hmac('sha256', $client, $this->secret);
    }
}
