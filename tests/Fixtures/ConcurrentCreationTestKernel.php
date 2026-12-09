<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Fixtures;

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Zhortein\SeoTrackingBundle\Tracking\Factory\PageCallFactoryInterface;
use Zhortein\SeoTrackingBundle\Tracking\Factory\PageCallHitFactoryInterface;

final class ConcurrentCreationTestKernel extends TestKernel
{
    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        parent::configureContainer($container, $loader);

        $container->register(ConcurrentPageCallFactory::class)->setPublic(true);
        $container->setAlias(PageCallFactoryInterface::class, ConcurrentPageCallFactory::class);
        $container->register(ConcurrentPageCallHitFactory::class)->setPublic(true);
        $container->setAlias(PageCallHitFactoryInterface::class, ConcurrentPageCallHitFactory::class);
    }
}
