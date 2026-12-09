<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tracking\Referrer;

/**
 * Reduces where a visit comes from to the host of another site, lowercase and without "www.".
 */
final readonly class TrackingReferrerNormalizer
{
    /**
     * Gives null for anything but a bare host name, so that no path or query is ever kept.
     */
    public function normalize(?string $referrer, ?string $pageUrl = null): ?string
    {
        $host = $this->host($referrer);
        $pageHost = null === $pageUrl ? null : $this->host(parse_url($pageUrl, PHP_URL_HOST));

        return $host === $pageHost ? null : $host;
    }

    private function host(mixed $value): ?string
    {
        if (!is_string($value) || false === filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }

        $host = (string) preg_replace('/^www\./', '', rtrim(strtolower($value), '.'));

        return '' === $host ? null : $host;
    }
}
