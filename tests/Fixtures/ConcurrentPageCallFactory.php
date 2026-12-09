<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Fixtures;

use Zhortein\SeoTrackingBundle\Entity\PageCall;
use Zhortein\SeoTrackingBundle\Entity\PageCallInterface;
use Zhortein\SeoTrackingBundle\Tracking\Factory\PageCallFactoryInterface;

/**
 * Lets a test run another request's work at the moment the controller decides to create a page call.
 */
final class ConcurrentPageCallFactory implements PageCallFactoryInterface
{
    public ?\Closure $concurrentRequest = null;

    public function create(): PageCallInterface
    {
        if (null !== $this->concurrentRequest) {
            ($this->concurrentRequest)();
            $this->concurrentRequest = null;
        }

        return new PageCall();
    }
}
