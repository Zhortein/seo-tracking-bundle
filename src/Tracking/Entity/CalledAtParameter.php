<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tracking\Entity;

use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Holds an instant as a query compares it with the calledAt column of hits.
 *
 * Hits are written at the time of PHP's default timezone, and their column may or may not keep it.
 */
final readonly class CalledAtParameter
{
    private function __construct(public \DateTimeImmutable $value, public ?string $type)
    {
    }

    /**
     * @param ClassMetadata<object> $hitMetadata
     */
    public static function fromInstant(\DateTimeImmutable $instant, ClassMetadata $hitMetadata): self
    {
        return new self($instant->setTimezone(new \DateTimeZone(date_default_timezone_get())), $hitMetadata->getTypeOfField('calledAt'));
    }
}
