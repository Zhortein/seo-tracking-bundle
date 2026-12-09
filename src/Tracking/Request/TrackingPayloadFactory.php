<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tracking\Request;

use Symfony\Component\HttpFoundation\Request;
use Zhortein\SeoTrackingBundle\Tracking\Dimension\TrackingDimensionNormalizer;
use Zhortein\SeoTrackingBundle\Tracking\Referrer\TrackingReferrerNormalizer;

final readonly class TrackingPayloadFactory
{
    /**
     * Several times what the bundle's script sends with the longest values it accepts.
     */
    private const int MAX_PAYLOAD_BYTES = 32768;

    public function __construct(
        private ?TrackingDimensionNormalizer $dimensionNormalizer = null,
        private ?TrackingReferrerNormalizer $referrerNormalizer = null,
    ) {
    }

    public function fromRequest(Request $request): TrackingPayload
    {
        $content = $request->getContent();
        if (strlen($content) > self::MAX_PAYLOAD_BYTES) {
            throw new \InvalidArgumentException(sprintf('The JSON payload cannot exceed %d bytes.', self::MAX_PAYLOAD_BYTES));
        }

        $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        if (!str_starts_with(ltrim($content), '{')) {
            throw new UnsupportedTrackingPayloadException('The JSON payload must be an object.');
        }

        $data = $this->object($decoded, 'JSON payload');

        $url = $this->requiredUrl($data, 'url');
        $canonicalUrl = $this->optionalUrl($data, 'canonicalUrl');
        $screen = $this->object($data['screen'] ?? [], '"screen" field');

        $routeArgs = $data['routeArgs'] ?? null;
        if (null !== $routeArgs) {
            $routeArgs = $this->object($routeArgs, '"routeArgs" field');
        }

        return new TrackingPayload(
            $url,
            $canonicalUrl,
            $this->optionalString($data, 'route', 255),
            $routeArgs,
            $this->shortenedString($data, 'campaign', 255),
            $this->shortenedString($data, 'medium', 255),
            $this->shortenedString($data, 'source', 255),
            $this->shortenedString($data, 'term', 255),
            $this->shortenedString($data, 'content', 255),
            $this->language($data),
            $this->optionalPositiveInt($screen, 'width'),
            $this->optionalPositiveInt($screen, 'height'),
            $this->optionalIdentifier($data, 'parentHitId'),
            $this->shortenedString($data, 'title', 255),
            $this->optionalString($data, 'type', 255),
            ($this->dimensionNormalizer ?? new TrackingDimensionNormalizer())->normalize($data['dimensions'] ?? null),
            ($this->referrerNormalizer ?? new TrackingReferrerNormalizer())->normalize($this->optionalText($data, 'referrer'), $url),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function language(array $data): ?string
    {
        $language = $this->optionalText($data, 'language');
        if (null === $language || mb_strlen($language) <= 10) {
            return $language;
        }

        // Shortened from its end as RFC 4647 lookup does, which never leaves a single-character subtag last.
        $subtags = explode('-', $language);
        while (mb_strlen(implode('-', $subtags)) > 10) {
            array_pop($subtags);
        }
        while (1 === mb_strlen((string) array_last($subtags))) {
            array_pop($subtags);
        }

        return [] === $subtags ? null : implode('-', $subtags);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function shortenedString(array $data, string $key, int $maxLength): ?string
    {
        $value = $this->optionalText($data, $key);

        return null === $value ? null : mb_substr($value, 0, $maxLength);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requiredUrl(array $data, string $key): string
    {
        $url = $this->optionalUrl($data, $key);
        if (null === $url) {
            throw new \InvalidArgumentException(sprintf('The "%s" field is required.', $key));
        }

        return $url;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalUrl(array $data, string $key): ?string
    {
        $url = $this->shortenedString($data, $key, 2048);
        if (null === $url) {
            return null;
        }

        $parts = parse_url($url);
        if (false === $parts || !isset($parts['scheme']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new \InvalidArgumentException(sprintf('The "%s" field must be an absolute HTTP(S) URL.', $key));
        }

        return $url;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalString(array $data, string $key, int $maxLength): ?string
    {
        $value = $this->optionalText($data, $key);
        if (null !== $value && mb_strlen($value) > $maxLength) {
            throw new \InvalidArgumentException(sprintf('The "%s" field is too long.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalText(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if (null === $value || '' === $value) {
            return null;
        }

        if (!is_string($value)) {
            throw new \InvalidArgumentException(sprintf('The "%s" field must be a string.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalPositiveInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;
        if (null === $value) {
            return null;
        }

        if (!is_int($value) || $value < 0) {
            throw new \InvalidArgumentException(sprintf('The "%s" field must be a positive integer.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalIdentifier(array $data, string $key): int|string|null
    {
        $value = $data[$key] ?? null;
        if (null === $value || '' === $value) {
            return null;
        }

        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value)) {
            return $value;
        }

        throw new \InvalidArgumentException(sprintf('The "%s" field must be a positive integer or a non-empty string.', $key));
    }

    /**
     * @return array<string, mixed>
     */
    private function object(mixed $value, string $field): array
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException(sprintf('The %s must be an object.', $field));
        }

        $object = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException(sprintf('The %s must be an object.', $field));
            }

            $object[$key] = $item;
        }

        return $object;
    }
}
