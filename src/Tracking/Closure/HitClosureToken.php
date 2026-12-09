<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tracking\Closure;

/**
 * Signs a hit identifier so that only the browser that opened the hit can close it.
 */
final readonly class HitClosureToken
{
    public function __construct(private string $secret)
    {
    }

    public function sign(int|string $hitId): string
    {
        return hash_hmac('sha256', 'closure:'.$hitId, $this->secret);
    }

    public function verify(int|string $hitId, mixed $token): bool
    {
        return is_string($token) && hash_equals($this->sign($hitId), $token);
    }
}
