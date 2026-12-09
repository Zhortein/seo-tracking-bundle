<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Fixtures;

use Zhortein\SeoTrackingBundle\Entity\PageCallHit;
use Zhortein\SeoTrackingBundle\Entity\PageCallHitInterface;
use Zhortein\SeoTrackingBundle\Tracking\Factory\PageCallHitFactoryInterface;

/**
 * Lets a test run another request's work once the controller has counted the call on its page call.
 */
final class ConcurrentPageCallHitFactory implements PageCallHitFactoryInterface
{
    public ?\Closure $concurrentRequest = null;

    public function create(): PageCallHitInterface
    {
        if (null !== $this->concurrentRequest) {
            ($this->concurrentRequest)();
            $this->concurrentRequest = null;
        }

        return new PageCallHit();
    }
}
