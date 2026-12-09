<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Statistics\DTO;

final readonly class HitObservation
{
    /**
     * @param array<string, string|int|float|bool> $dimensions
     */
    public function __construct(
        public ?\DateTimeImmutable $calledAt,
        public bool $bot,
        public bool $closed,
        public ?int $durationSeconds,
        public string $pageUrl,
        public ?string $route,
        public ?string $source,
        public ?string $campaign,
        public ?string $medium,
        public ?string $pageType,
        public ?string $language,
        public array $dimensions = [],
        public ?string $referrer = null,
    ) {
    }
}
