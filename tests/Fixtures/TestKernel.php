<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Fixtures;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Zhortein\SeoTrackingBundle\Journey\JourneyProviderInterface;
use Zhortein\SeoTrackingBundle\Statistics\Cache\StatisticsReportCacheInterface;
use Zhortein\SeoTrackingBundle\Statistics\Export\CsvStatisticsExporterInterface;
use Zhortein\SeoTrackingBundle\Statistics\Pagination\ObservationBrowserInterface;
use Zhortein\SeoTrackingBundle\Statistics\StatisticsProviderInterface;
use Zhortein\SeoTrackingBundle\ZhorteinSeoTrackingBundle;

class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new TwigBundle();
        yield new ZhorteinSeoTrackingBundle();
    }

    public function getProjectDir(): string
    {
        return sys_get_temp_dir().'/zhortein-seo-tracking-bundle-tests';
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir().'/var/cache/'.hash('xxh3', static::class).'/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return $this->getProjectDir().'/var/log';
    }

    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $databaseUrl = getenv('SEO_TRACKING_TEST_DATABASE_URL');
        $dbal = is_string($databaseUrl) && '' !== $databaseUrl
            ? ['url' => $databaseUrl]
            : [
                'driver' => 'pdo_sqlite',
                'memory' => true,
            ];

        $container->loadFromExtension('framework', [
            'secret' => 'test',
            'test' => true,
            'router' => ['utf8' => true],
            'default_locale' => 'en',
            'translator' => ['fallbacks' => ['en']],
        ]);
        $container->loadFromExtension('doctrine', [
            'dbal' => $dbal,
            'orm' => [
                'auto_mapping' => true,
                'use_schema_editor_api' => true,
            ],
        ]);
        $container->loadFromExtension('twig', [
            'strict_variables' => true,
        ]);
        $container->setAlias('test.asset_mapper', AssetMapperInterface::class)->setPublic(true);
        $container->setAlias('test.journey_provider', JourneyProviderInterface::class)->setPublic(true);
        $container->setAlias('test.csv_statistics_exporter', CsvStatisticsExporterInterface::class)->setPublic(true);
        $container->setAlias('test.observation_browser', ObservationBrowserInterface::class)->setPublic(true);
        $container->setAlias('test.statistics_provider', StatisticsProviderInterface::class)->setPublic(true);
        $container->setAlias('test.statistics_report_cache', StatisticsReportCacheInterface::class)->setPublic(true);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(dirname(__DIR__, 2).'/config/routes.yaml');
    }
}
