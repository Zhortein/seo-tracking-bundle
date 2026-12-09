<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Fixtures;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Zhortein\SeoTrackingBundle\Entity\PageCallHit;

/**
 * Maps the hit's calledAt with a timezone, as a custom entity may.
 */
final class TimezonedCalledAtListener
{
    public function loadClassMetadata(LoadClassMetadataEventArgs $event): void
    {
        $metadata = $event->getClassMetadata();
        if (PageCallHit::class === $metadata->getName()) {
            $metadata->fieldMappings['calledAt']->type = Types::DATETIMETZ_IMMUTABLE;
        }
    }
}
