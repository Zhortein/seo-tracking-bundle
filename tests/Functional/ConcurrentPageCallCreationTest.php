<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Zhortein\SeoTrackingBundle\Controller\PageCallController;
use Zhortein\SeoTrackingBundle\Entity\PageCall;
use Zhortein\SeoTrackingBundle\Entity\PageCallHit;
use Zhortein\SeoTrackingBundle\Tests\Fixtures\ConcurrentCreationTestKernel;
use Zhortein\SeoTrackingBundle\Tests\Fixtures\ConcurrentPageCallFactory;
use Zhortein\SeoTrackingBundle\Tracking\Grouping\PageCallGroupingKeyGeneratorInterface;

final class ConcurrentPageCallCreationTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testTwoFirstVisitsOfAPageAtOnceAreBothRecorded(): void
    {
        $kernel = new ConcurrentCreationTestKernel('test', true);
        $kernel->boot();
        $schemaTool = null;
        $metadata = [];

        try {
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $entityManager = $container->get(EntityManagerInterface::class);
            $controller = $container->get(PageCallController::class);
            $dispatcher = $container->get(EventDispatcherInterface::class);
            $factory = $container->get(ConcurrentPageCallFactory::class);
            $generator = $container->get(PageCallGroupingKeyGeneratorInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
            self::assertInstanceOf(PageCallController::class, $controller);
            self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
            self::assertInstanceOf(ConcurrentPageCallFactory::class, $factory);
            self::assertInstanceOf(PageCallGroupingKeyGeneratorInterface::class, $generator);

            $metadata = [$entityManager->getClassMetadata(PageCall::class), $entityManager->getClassMetadata(PageCallHit::class)];
            $schemaTool = new SchemaTool($entityManager);
            $schemaTool->createSchema($metadata);
            $url = 'https://example.test/new';
            $utm = ['campaign' => null, 'medium' => null, 'source' => null, 'term' => null, 'content' => null];
            $pageCalls = $metadata[0];
            $factory->concurrentRequest = static fn () => $entityManager->getConnection()->insert($pageCalls->getTableName(), [
                $pageCalls->getColumnName('url') => $url,
                $pageCalls->getColumnName('groupingKey') => $generator->generate($url, $utm, false),
                $pageCalls->getColumnName('nbCalls') => 1,
                $pageCalls->getColumnName('firstCalledAt') => '2026-07-10 10:00:00',
                $pageCalls->getColumnName('bot') => 0,
                $pageCalls->getColumnName('idSite') => 0,
            ]);

            $response = $controller->track(new Request(content: json_encode(['url' => $url], JSON_THROW_ON_ERROR)), $entityManager, $dispatcher);

            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $manager = $container->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $manager);
            $pageCall = $manager->getRepository(PageCall::class)->findOneBy([]);
            self::assertInstanceOf(PageCall::class, $pageCall);
            self::assertSame([1, 2, 1], [
                $manager->getRepository(PageCall::class)->count([]),
                $pageCall->getNbCalls(),
                $manager->getRepository(PageCallHit::class)->count([]),
            ]);
        } finally {
            if ($schemaTool instanceof SchemaTool) {
                $schemaTool->dropSchema(array_reverse($metadata));
            }
            $kernel->shutdown();
        }
    }
}
