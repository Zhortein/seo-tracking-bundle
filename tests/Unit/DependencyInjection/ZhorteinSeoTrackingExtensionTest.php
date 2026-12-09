<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Unit\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Zhortein\SeoTrackingBundle\DependencyInjection\Extension\ZhorteinSeoTrackingExtension;

final class ZhorteinSeoTrackingExtensionTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/'.uniqid('zhortein-seo-tracking-project-', true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testTheRouteImportIsAddedOnlyToAnApplicationWithoutIt(): void
    {
        $import = $this->projectDir.'/config/routes/zhortein_seo_tracking.yaml';

        $this->load([]);
        self::assertStringContainsString("resource: '@ZhorteinSeoTrackingBundle/config/routes.yaml'", (string) file_get_contents($import));

        file_put_contents($import, "zhortein_seo_tracking:\n    resource: '@ZhorteinSeoTrackingBundle/config/routes.yaml'\n    prefix: /audience\n");
        $this->load([]);
        self::assertStringContainsString('prefix: /audience', (string) file_get_contents($import));
    }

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
        $container->setParameter('kernel.project_dir', $this->projectDir);
        (new ZhorteinSeoTrackingExtension())->load([$config], $container);

        return $container;
    }
}
