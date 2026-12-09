<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Unit\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Zhortein\SeoTrackingBundle\DependencyInjection\Extension\ZhorteinSeoTrackingExtension;

final class ZhorteinSeoTrackingExtensionTest extends TestCase
{
    public function testAnExplicitTemplateTakesPrecedenceOverTheTheme(): void
    {
        $container = $this->load(['statistics' => ['theme' => 'html5', 'template' => 'admin/statistics.html.twig']]);

        self::assertSame('admin/statistics.html.twig', $container->getParameter('zhortein_seo_tracking.statistics.template'));
    }

    public function testConsentGrantAndRevokeEventsMustDiffer(): void
    {
        $this->expectException(\LogicException::class);

        $this->load(['consent' => ['grant_event' => 'cmp:analytics', 'revoke_event' => 'cmp:analytics']]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir().'/zhortein-seo-tracking-bundle-tests');
        (new ZhorteinSeoTrackingExtension())->load([$config], $container);

        return $container;
    }
}
