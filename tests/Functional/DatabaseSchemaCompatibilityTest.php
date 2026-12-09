<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Functional;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Zhortein\SeoTrackingBundle\Controller\PageCallController;
use Zhortein\SeoTrackingBundle\DataLifecycle\Grouping\GroupingBackfillOptions;
use Zhortein\SeoTrackingBundle\DataLifecycle\Grouping\HistoricalGroupingKeyBackfiller;
use Zhortein\SeoTrackingBundle\DataLifecycle\Retention\HitRetentionPurger;
use Zhortein\SeoTrackingBundle\DataLifecycle\Retention\RetentionPurgeOptions;
use Zhortein\SeoTrackingBundle\Entity\PageCall;
use Zhortein\SeoTrackingBundle\Entity\PageCallHit;
use Zhortein\SeoTrackingBundle\Journey\Filter\JourneyFilter;
use Zhortein\SeoTrackingBundle\Journey\JourneyProviderInterface;
use Zhortein\SeoTrackingBundle\Statistics\Filter\StatisticsFilter;
use Zhortein\SeoTrackingBundle\Statistics\StatisticsProviderInterface;
use Zhortein\SeoTrackingBundle\Tests\Fixtures\ConcurrentCreationTestKernel;
use Zhortein\SeoTrackingBundle\Tests\Fixtures\ConcurrentPageCallHitFactory;
use Zhortein\SeoTrackingBundle\Tests\Fixtures\TestKernel;
use Zhortein\SeoTrackingBundle\Tests\Fixtures\TimezonedCalledAtTestKernel;

final class DatabaseSchemaCompatibilityTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testPeriodBoundsFollowACalledAtColumnWithATimezone(): void
    {
        date_default_timezone_set('Europe/Paris');
        $kernel = new TimezonedCalledAtTestKernel('test', true);
        $kernel->boot();
        $schemaTool = null;
        $metadata = [];

        try {
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $entityManager = $container->get(EntityManagerInterface::class);
            $statistics = $container->get(StatisticsProviderInterface::class);
            $journeys = $container->get(JourneyProviderInterface::class);
            $purger = $container->get(HitRetentionPurger::class);
            self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
            self::assertInstanceOf(StatisticsProviderInterface::class, $statistics);
            self::assertInstanceOf(JourneyProviderInterface::class, $journeys);
            self::assertInstanceOf(HitRetentionPurger::class, $purger);

            $metadata = [$entityManager->getClassMetadata(PageCall::class), $entityManager->getClassMetadata(PageCallHit::class)];
            $schemaTool = new SchemaTool($entityManager);
            $schemaTool->createSchema($metadata);
            // Written at the time of the default timezone, as the tracking endpoint does.
            $calledAt = new \DateTimeImmutable('2026-07-10 12:00:00');
            $pageCall = (new PageCall())->setUrl('https://example.test/timezone')->setNbCalls(1)->setFirstCalledAt($calledAt)->setBot(false);
            $entityManager->persist($pageCall);
            $entityManager->persist((new PageCallHit())->setPageCall($pageCall)->setCalledAt($calledAt)->setBot(false));
            $entityManager->flush();

            $from = new \DateTimeImmutable('2026-07-10 09:59:00 UTC');
            $to = new \DateTimeImmutable('2026-07-10 10:01:00 UTC');
            self::assertSame(1, $statistics->report(new StatisticsFilter($from, $to))->summary->pageCalls);
            self::assertSame(1, $journeys->report(new JourneyFilter($from, $to))->summary->observedHits);
            self::assertSame(0, $purger->purge(new RetentionPurgeOptions($from))->candidateHits);
        } finally {
            if ($schemaTool instanceof SchemaTool && [] !== $metadata) {
                $schemaTool->dropSchema(array_reverse($metadata));
            }
            $kernel->shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testACallCountedByAnotherRequestMeanwhileIsKept(): void
    {
        $kernel = new ConcurrentCreationTestKernel('test', true);
        $kernel->boot();
        $schemaTool = null;
        $metadata = [];
        $other = null;

        try {
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $entityManager = $container->get(EntityManagerInterface::class);
            $controller = $container->get(PageCallController::class);
            $dispatcher = $container->get(EventDispatcherInterface::class);
            $hitFactory = $container->get(ConcurrentPageCallHitFactory::class);
            self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
            self::assertInstanceOf(PageCallController::class, $controller);
            self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
            self::assertInstanceOf(ConcurrentPageCallHitFactory::class, $hitFactory);

            $platform = $entityManager->getConnection()->getDatabasePlatform();
            $lockTimeout = match (true) {
                $platform instanceof PostgreSQLPlatform => "SET lock_timeout = '500ms'",
                $platform instanceof AbstractMySQLPlatform => 'SET SESSION innodb_lock_wait_timeout = 1',
                default => null,
            };
            if (null === $lockTimeout) {
                self::markTestSkipped('Two requests write one row at a time only on a database with row locks.');
            }

            $metadata = [$entityManager->getClassMetadata(PageCall::class), $entityManager->getClassMetadata(PageCallHit::class)];
            $schemaTool = new SchemaTool($entityManager);
            $schemaTool->createSchema($metadata);
            $request = static fn (): Request => new Request(content: '{"url":"https://example.test/busy"}');
            $first = $controller->track($request(), $entityManager, $dispatcher);
            self::assertSame(200, $first->getStatusCode());

            // Another request counts a call to the same page while this one writes its hit.
            $dsnParser = new DsnParser(['mariadb' => 'pdo_mysql', 'mysql' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql']);
            $other = DriverManager::getConnection($dsnParser->parse((string) getenv('SEO_TRACKING_TEST_DATABASE_URL')));
            $other->executeStatement($lockTimeout);
            $countAnotherCall = static fn (): int|string => $other->executeStatement(sprintf(
                'UPDATE %s SET %2$s = %2$s + 1',
                $metadata[0]->getTableName(),
                $metadata[0]->getColumnName('nbCalls'),
            ));
            $waiting = false;
            $hitFactory->concurrentRequest = static function () use ($countAnotherCall, &$waiting): void {
                try {
                    $countAnotherCall();
                } catch (DriverException) {
                    // It waits for this request to finish writing.
                    $waiting = true;
                }
            };
            $second = $controller->track($request(), $entityManager, $dispatcher);
            self::assertSame(200, $second->getStatusCode());
            if ($waiting) {
                $countAnotherCall();
            }

            $entityManager->clear();
            $pageCall = $entityManager->getRepository(PageCall::class)->findOneBy([]);
            self::assertInstanceOf(PageCall::class, $pageCall);
            self::assertSame(3, $pageCall->getNbCalls());
        } finally {
            $other?->close();
            if ($schemaTool instanceof SchemaTool && [] !== $metadata) {
                $schemaTool->dropSchema(array_reverse($metadata));
            }
            $kernel->shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testDefaultSchemaAndNullUtmGroupingOnConfiguredDatabase(): void
    {
        $kernel = new TestKernel('test', true);
        $kernel->boot();
        $schemaTool = null;
        $metadata = [];

        try {
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $entityManager = $container->get(EntityManagerInterface::class);
            $controller = $container->get(PageCallController::class);
            $dispatcher = $container->get(EventDispatcherInterface::class);
            $backfiller = $container->get(HistoricalGroupingKeyBackfiller::class);
            $purger = $container->get(HitRetentionPurger::class);
            $journeys = $container->get('test.journey_provider');
            $statistics = $container->get('test.statistics_provider');
            self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
            self::assertInstanceOf(PageCallController::class, $controller);
            self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
            self::assertInstanceOf(HistoricalGroupingKeyBackfiller::class, $backfiller);
            self::assertInstanceOf(HitRetentionPurger::class, $purger);
            self::assertInstanceOf(JourneyProviderInterface::class, $journeys);
            self::assertInstanceOf(StatisticsProviderInterface::class, $statistics);

            $metadata = [
                $entityManager->getClassMetadata(PageCall::class),
                $entityManager->getClassMetadata(PageCallHit::class),
            ];
            $schemaTool = new SchemaTool($entityManager);
            $schemaTool->createSchema($metadata);

            $request = new Request(content: '{"url":"https://example.test/database","dimensions":{"tenant":"demo"}}');
            $first = $controller->track($request, $entityManager, $dispatcher);
            $firstData = json_decode((string) $first->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($firstData);
            $second = $controller->track(
                new Request(content: json_encode([
                    'url' => 'https://example.test/database',
                    'parentHitId' => $firstData['hitId'],
                ], JSON_THROW_ON_ERROR)),
                $entityManager,
                $dispatcher,
            );

            self::assertSame(200, $first->getStatusCode(), (string) $first->getContent());
            self::assertSame(200, $second->getStatusCode(), (string) $second->getContent());
            self::assertSame(1, $entityManager->getRepository(PageCall::class)->count([]));
            self::assertSame(2, $entityManager->getRepository(PageCallHit::class)->count([]));
            $firstHit = $entityManager->getRepository(PageCallHit::class)->find($firstData['hitId']);
            self::assertInstanceOf(PageCallHit::class, $firstHit);
            self::assertSame(['tenant' => 'demo'], $firstHit->getDimensions());
            $journeyReport = $journeys->report();
            self::assertSame(2, $journeyReport->summary->observedHits);
            self::assertSame(1, $journeyReport->summary->linkedHits);
            self::assertCount(1, $journeyReport->topTransitions);
            $statisticsReport = $statistics->report(new StatisticsFilter(dimensions: ['tenant' => 'demo']));
            self::assertSame(1, $statisticsReport->summary->pageCalls);
            self::assertSame('tenant', $statisticsReport->dimensions[0]->name);
            self::assertSame('demo', $statisticsReport->dimensions[0]->values[0]->value);

            $historical = (new PageCall())
                ->setUrl('https://example.test/database')
                ->setRoute(null)
                ->setRouteArgs(null)
                ->setCampaign(null)
                ->setMedium(null)
                ->setSource(null)
                ->setTerm(null)
                ->setContent(null)
                ->setNbCalls(1)
                ->setFirstCalledAt(new \DateTimeImmutable('2025-01-01'))
                ->setLastCalledAt(new \DateTimeImmutable('2025-01-01'))
                ->setBot(false);
            $historicalHit = (new PageCallHit())
                ->setPageCall($historical)
                ->setCalledAt(new \DateTimeImmutable('2025-01-01'))
                ->setBot(false);
            $entityManager->persist($historical);
            $entityManager->persist($historicalHit);
            $entityManager->flush();

            $result = $backfiller->run(new GroupingBackfillOptions(true, true, 1));
            self::assertSame(1, $result->merged);
            self::assertSame(1, $entityManager->getRepository(PageCall::class)->count([]));
            self::assertSame(3, $entityManager->getRepository(PageCallHit::class)->count([]));

            $purge = $purger->purge(new RetentionPurgeOptions(
                new \DateTimeImmutable('2026-01-01'),
                true,
                1,
            ));
            self::assertSame(1, $purge->purgedHits);
            self::assertSame(1, $entityManager->getRepository(PageCall::class)->count([]));
            self::assertSame(2, $entityManager->getRepository(PageCallHit::class)->count([]));

            $remainingPageCall = $entityManager->getRepository(PageCall::class)->findOneBy([]);
            self::assertInstanceOf(PageCall::class, $remainingPageCall);
            self::assertSame(2, $remainingPageCall->getNbCalls());

            foreach (['abc', '2147483648', PHP_INT_MAX] as $impossibleHitId) {
                $request = new Request(content: json_encode(['hitId' => $impossibleHitId], JSON_THROW_ON_ERROR));
                self::assertSame(404, $controller->exit($request, $entityManager, $dispatcher)->getStatusCode());
            }
            $orphan = $controller->track(
                new Request(content: '{"url":"https://example.test/database","parentHitId":"abc"}'),
                $entityManager,
                $dispatcher,
            );
            self::assertSame(200, $orphan->getStatusCode(), (string) $orphan->getContent());
        } finally {
            if ($schemaTool instanceof SchemaTool && [] !== $metadata) {
                // PostgreSQL refuses to drop the page call table while the hit table still references it.
                $schemaTool->dropSchema(array_reverse($metadata));
            }
            $kernel->shutdown();
        }
    }
}
