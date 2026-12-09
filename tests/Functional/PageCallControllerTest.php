<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Zhortein\SeoTrackingBundle\Controller\PageCallController;
use Zhortein\SeoTrackingBundle\Entity\PageCall;
use Zhortein\SeoTrackingBundle\Entity\PageCallHit;
use Zhortein\SeoTrackingBundle\Event\PageCallExitEvent;
use Zhortein\SeoTrackingBundle\Tests\Fixtures\TestKernel;

#[RunTestsInSeparateProcesses]
final class PageCallControllerTest extends TestCase
{
    private TestKernel $kernel;
    private EntityManagerInterface $entityManager;
    private PageCallController $controller;
    private EventDispatcherInterface $dispatcher;

    protected function setUp(): void
    {
        $this->kernel = new TestKernel('test', true);
        $this->kernel->boot();

        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $entityManager = $container->get(EntityManagerInterface::class);
        $controller = $container->get(PageCallController::class);
        $dispatcher = $container->get(EventDispatcherInterface::class);

        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        self::assertInstanceOf(PageCallController::class, $controller);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $this->entityManager = $entityManager;
        $this->controller = $controller;
        $this->dispatcher = $dispatcher;

        $metadata = [
            $this->entityManager->getClassMetadata(PageCall::class),
            $this->entityManager->getClassMetadata(PageCallHit::class),
        ];
        (new SchemaTool($this->entityManager))->createSchema($metadata);
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testMinimalPayloadIsTrackedAndNullableUtmValuesAreGrouped(): void
    {
        $first = $this->track([
            'url' => 'https://example.test/article',
        ], '2001:db8:1234:5678:90ab:cdef:1234:5678');
        $second = $this->track([
            'url' => 'https://example.test/article',
        ], '2001:db8:1234:5678:ffff::1');

        self::assertSame(200, $first->getStatusCode());
        self::assertSame(200, $second->getStatusCode());
        self::assertSame(1, $this->entityManager->getRepository(PageCall::class)->count([]));
        self::assertSame(2, $this->entityManager->getRepository(PageCallHit::class)->count([]));

        $pageCall = $this->entityManager->getRepository(PageCall::class)->findOneBy([]);
        self::assertInstanceOf(PageCall::class, $pageCall);
        self::assertSame(2, $pageCall->getNbCalls());
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $pageCall->getGroupingKey());

        $hits = $this->entityManager->getRepository(PageCallHit::class)->findBy([], ['id' => 'ASC']);
        self::assertSame('2001:db8:1234:5678::', $hits[0]->getAnonymizedIp());
        self::assertSame('2001:db8:1234:5678::', $hits[1]->getAnonymizedIp());
    }

    public function testCanonicalAndObservedUrlsAreBothPreserved(): void
    {
        $this->track([
            'url' => 'https://example.test/article?variant=one',
            'canonicalUrl' => 'https://example.test/article',
        ]);

        $pageCall = $this->entityManager->getRepository(PageCall::class)->findOneBy([]);
        $hit = $this->entityManager->getRepository(PageCallHit::class)->findOneBy([]);

        self::assertInstanceOf(PageCall::class, $pageCall);
        self::assertInstanceOf(PageCallHit::class, $hit);
        self::assertSame('https://example.test/article', $pageCall->getUrl());
        self::assertSame('https://example.test/article', $pageCall->getCanonicalUrl());
        self::assertSame('https://example.test/article?variant=one', $hit->getUrl());
    }

    public function testTheHitKeepsTheSiteTheVisitorCameFromNotTheTrackedPage(): void
    {
        $fromSearch = new Request(
            server: ['HTTP_REFERER' => 'https://example.test/article'],
            content: '{"url":"https://example.test/article","referrer":"www.search.example"}',
        );
        $direct = new Request(
            server: ['HTTP_REFERER' => 'https://example.test/article'],
            content: '{"url":"https://example.test/article"}',
        );
        $this->controller->track($fromSearch, $this->entityManager, $this->dispatcher);
        $this->controller->track($direct, $this->entityManager, $this->dispatcher);

        $hits = $this->entityManager->getRepository(PageCallHit::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(['search.example', null], array_map(static fn (PageCallHit $hit): ?string => $hit->getReferrer(), $hits));
    }

    public function testHitClosureIsIdempotent(): void
    {
        $tracked = $this->track(['url' => 'https://example.test/article']);
        $trackedData = json_decode((string) $tracked->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($trackedData);

        $exits = 0;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(PageCallExitEvent::class, static function () use (&$exits): void {
            ++$exits;
        });

        foreach ([null, 'forged'] as $token) {
            $forged = new Request(content: json_encode(['hitId' => $trackedData['hitId'], 'exitToken' => $token], JSON_THROW_ON_ERROR));
            self::assertSame(404, $this->controller->exit($forged, $this->entityManager, $dispatcher)->getStatusCode());
        }

        $request = new Request(content: json_encode($trackedData, JSON_THROW_ON_ERROR));
        $first = $this->controller->exit($request, $this->entityManager, $dispatcher);
        $second = $this->controller->exit($request, $this->entityManager, $dispatcher);

        self::assertSame(['status' => 'ok'], json_decode((string) $first->getContent(), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(['status' => 'already_closed'], json_decode((string) $second->getContent(), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(1, $exits);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function track(array $payload, string $remoteAddress = '203.0.113.87'): \Symfony\Component\HttpFoundation\JsonResponse
    {
        $request = new Request(
            server: ['REMOTE_ADDR' => $remoteAddress],
            content: json_encode($payload, JSON_THROW_ON_ERROR),
        );

        return $this->controller->track($request, $this->entityManager, $this->dispatcher);
    }
}
