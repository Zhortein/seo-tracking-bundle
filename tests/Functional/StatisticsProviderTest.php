<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Zhortein\SeoTrackingBundle\DataLifecycle\Retention\HitRetentionPurgerInterface;
use Zhortein\SeoTrackingBundle\DataLifecycle\Retention\RetentionPurgeOptions;
use Zhortein\SeoTrackingBundle\Entity\PageCall;
use Zhortein\SeoTrackingBundle\Entity\PageCallHit;
use Zhortein\SeoTrackingBundle\Journey\Filter\JourneyFilter;
use Zhortein\SeoTrackingBundle\Journey\JourneyProviderInterface;
use Zhortein\SeoTrackingBundle\Statistics\Export\CsvStatisticsExporterInterface;
use Zhortein\SeoTrackingBundle\Statistics\Filter\StatisticsFilter;
use Zhortein\SeoTrackingBundle\Statistics\Pagination\ObservationBrowserInterface;
use Zhortein\SeoTrackingBundle\Statistics\Pagination\ObservationPageRequest;
use Zhortein\SeoTrackingBundle\Statistics\StatisticsProviderInterface;
use Zhortein\SeoTrackingBundle\Tests\Fixtures\TestKernel;

final class StatisticsProviderTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testDoctrineSourceAppliesPeriodRobotAndPageTypeFilters(): void
    {
        $kernel = new TestKernel('test', true);
        $kernel->boot();

        try {
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $entityManager = $container->get(EntityManagerInterface::class);
            $provider = $container->get(StatisticsProviderInterface::class);
            $browser = $container->get(ObservationBrowserInterface::class);
            $exporter = $container->get(CsvStatisticsExporterInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
            self::assertInstanceOf(StatisticsProviderInterface::class, $provider);
            self::assertInstanceOf(ObservationBrowserInterface::class, $browser);
            self::assertInstanceOf(CsvStatisticsExporterInterface::class, $exporter);

            (new SchemaTool($entityManager))->createSchema([
                $entityManager->getClassMetadata(PageCall::class),
                $entityManager->getClassMetadata(PageCallHit::class),
            ]);

            $this->persistHit(
                $entityManager,
                'human-article',
                new \DateTimeImmutable('2026-07-10 10:00:00 UTC'),
                false,
                'article',
                12,
                ['tenant' => 'acme', 'plan' => 'pro', 'version' => 1],
                'search.example',
            );
            $this->persistHit(
                $entityManager,
                'human-article-other-tenant',
                new \DateTimeImmutable('2026-07-10 11:00:00 UTC'),
                false,
                'article',
                18,
                ['tenant' => 'acme', 'plan' => 'free', 'version' => '1'],
                // An address rather than a host, such as the tracked page stored by earlier versions.
                'https://example.test/human-article-other-tenant',
            );
            $this->persistHit(
                $entityManager,
                'robot-home',
                new \DateTimeImmutable('2026-07-11 10:00:00 UTC'),
                true,
                'home',
                30,
                [],
            );
            $entityManager->flush();

            $report = $provider->report(new StatisticsFilter(
                from: new \DateTimeImmutable('2026-07-10 00:00:00 UTC'),
                to: new \DateTimeImmutable('2026-07-10 23:59:59 UTC'),
                bot: false,
                pageType: 'article',
                dimensions: ['tenant' => 'acme', 'version' => 1],
            ));

            self::assertSame(1, $report->summary->pageCalls);
            self::assertSame(1, $report->summary->humanHits);
            self::assertSame(0, $report->summary->robotHits);
            self::assertSame(12.0, $report->summary->averageDurationSeconds);
            self::assertSame('https://example.test/human-article', $report->topPages[0]->label);
            self::assertSame(['plan', 'tenant', 'version'], array_column($report->dimensions, 'name'));
            self::assertSame('pro', $report->dimensions[0]->values[0]->value);
            self::assertSame('integer', $report->dimensions[2]->values[0]->type);
            self::assertSame(['search.example'], array_column($provider->report()->referrers, 'label'));
            self::assertSame(2, $provider->report(new StatisticsFilter(bot: false))->summary->pageCalls);
            self::assertSame(1, $provider->report(new StatisticsFilter(pageType: 'home'))->summary->pageCalls);
            self::assertSame(1, $provider->report(new StatisticsFilter(new \DateTimeImmutable('2026-07-11 00:00:00 UTC')))->summary->pageCalls);

            $page = $browser->page(
                new StatisticsFilter(
                    from: new \DateTimeImmutable('2026-07-10 00:00:00 UTC'),
                    to: new \DateTimeImmutable('2026-07-10 23:59:59 UTC'),
                    bot: false,
                    pageType: 'article',
                    dimensions: ['tenant' => 'acme'],
                ),
                new ObservationPageRequest(0, 1),
            );

            self::assertSame(['https://example.test/human-article'], array_column($page->items, 'pageUrl'));
            self::assertTrue($page->hasMore);
            self::assertSame(1, $page->nextOffset());

            $csv = implode('', iterator_to_array($exporter->export(new StatisticsFilter(
                from: new \DateTimeImmutable('2026-07-10 00:00:00 UTC'),
                to: new \DateTimeImmutable('2026-07-10 23:59:59 UTC'),
                bot: false,
                pageType: 'article',
                dimensions: ['tenant' => 'acme', 'version' => 1],
            )), false));

            self::assertStringContainsString('"https://example.test/human-article"', $csv);
            self::assertStringContainsString('"{""plan"":""pro"",""tenant"":""acme"",""version"":1}"', $csv);
            self::assertStringNotContainsString('human-article-other-tenant', $csv);
            self::assertStringNotContainsString('robot-home', $csv);
            self::assertSame(2, substr_count($csv, "\n"));
        } finally {
            $kernel->shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testPeriodBoundsAreInstantsWhateverTheDefaultTimezone(): void
    {
        date_default_timezone_set('Europe/Paris');
        $kernel = new TestKernel('test', true);
        $kernel->boot();

        try {
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $entityManager = $container->get(EntityManagerInterface::class);
            $provider = $container->get(StatisticsProviderInterface::class);
            $journeys = $container->get(JourneyProviderInterface::class);
            $purger = $container->get(HitRetentionPurgerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
            self::assertInstanceOf(StatisticsProviderInterface::class, $provider);
            self::assertInstanceOf(JourneyProviderInterface::class, $journeys);
            self::assertInstanceOf(HitRetentionPurgerInterface::class, $purger);

            (new SchemaTool($entityManager))->createSchema([
                $entityManager->getClassMetadata(PageCall::class),
                $entityManager->getClassMetadata(PageCallHit::class),
            ]);
            // Hits are written at the current time of the default timezone, as the tracking endpoint does.
            $this->persistHit($entityManager, 'noon', new \DateTimeImmutable('2026-07-10 12:00:00'), false, 'article', 5, []);
            $entityManager->flush();

            $from = new \DateTimeImmutable('2026-07-10 09:59:00 UTC');
            $to = new \DateTimeImmutable('2026-07-10 10:01:00 UTC');

            self::assertSame(1, $provider->report(new StatisticsFilter($from, $to))->summary->pageCalls);
            self::assertSame(1, $journeys->report(new JourneyFilter($from, $to))->summary->observedHits);
            self::assertSame(0, $purger->purge(new RetentionPurgeOptions($from))->candidateHits);
            self::assertSame(1, $purger->purge(new RetentionPurgeOptions($to))->candidateHits);
        } finally {
            $kernel->shutdown();
        }
    }

    /**
     * @param array<string, string|int|float|bool> $dimensions
     */
    private function persistHit(
        EntityManagerInterface $entityManager,
        string $slug,
        \DateTimeImmutable $calledAt,
        bool $bot,
        string $pageType,
        int $duration,
        array $dimensions,
        ?string $referrer = null,
    ): void {
        $pageCall = (new PageCall())
            ->setUrl('https://example.test/'.$slug)
            ->setGroupingKey(hash('sha256', $slug))
            ->setNbCalls(1)
            ->setFirstCalledAt($calledAt)
            ->setLastCalledAt($calledAt)
            ->setBot($bot);
        $hit = (new PageCallHit())
            ->setPageCall($pageCall)
            ->setCalledAt($calledAt)
            ->setExitedAt($calledAt->modify(sprintf('+%d seconds', $duration)))
            ->setPageType($pageType)
            ->setLanguage('en')
            ->setDimensions($dimensions)
            ->setReferrer($referrer)
            ->setBot($bot);

        $entityManager->persist($pageCall);
        $entityManager->persist($hit);
    }
}
