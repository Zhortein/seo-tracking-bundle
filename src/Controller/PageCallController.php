<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Controller;

use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Zhortein\SeoTrackingBundle\Entity\PageCallHitInterface;
use Zhortein\SeoTrackingBundle\Entity\PageCallInterface;
use Zhortein\SeoTrackingBundle\Event\PageCallExitEvent;
use Zhortein\SeoTrackingBundle\Event\PageCallTrackedEvent;
use Zhortein\SeoTrackingBundle\Tracking\Bot\BotClassifierInterface;
use Zhortein\SeoTrackingBundle\Tracking\Closure\HitClosureToken;
use Zhortein\SeoTrackingBundle\Tracking\Consent\TrackingConsentCheckerInterface;
use Zhortein\SeoTrackingBundle\Tracking\Entity\TrackingEntityAccessor;
use Zhortein\SeoTrackingBundle\Tracking\Factory\PageCallFactoryInterface;
use Zhortein\SeoTrackingBundle\Tracking\Factory\PageCallHitFactoryInterface;
use Zhortein\SeoTrackingBundle\Tracking\Grouping\PageCallGroupingKeyGeneratorInterface;
use Zhortein\SeoTrackingBundle\Tracking\InvalidEvent\InvalidTrackingEventFactory;
use Zhortein\SeoTrackingBundle\Tracking\InvalidEvent\InvalidTrackingEventReason;
use Zhortein\SeoTrackingBundle\Tracking\InvalidEvent\InvalidTrackingEventReporterInterface;
use Zhortein\SeoTrackingBundle\Tracking\Ip\IpAnonymizerInterface;
use Zhortein\SeoTrackingBundle\Tracking\RateLimit\TrackingEndpoint;
use Zhortein\SeoTrackingBundle\Tracking\RateLimit\TrackingRateLimitDecision;
use Zhortein\SeoTrackingBundle\Tracking\RateLimit\TrackingRateLimiterInterface;
use Zhortein\SeoTrackingBundle\Tracking\Request\TrackingPayload;
use Zhortein\SeoTrackingBundle\Tracking\Request\TrackingPayloadFactory;
use Zhortein\SeoTrackingBundle\Tracking\Request\UnsupportedTrackingPayloadException;

class PageCallController extends AbstractController
{
    /**
     * @param class-string<PageCallInterface>    $pageCallClass
     * @param class-string<PageCallHitInterface> $pageCallHitClass
     */
    public function __construct(
        private readonly string $pageCallClass,
        private readonly string $pageCallHitClass,
        private readonly PageCallFactoryInterface $pageCallFactory,
        private readonly PageCallHitFactoryInterface $pageCallHitFactory,
        private readonly TrackingPayloadFactory $payloadFactory,
        private readonly PageCallGroupingKeyGeneratorInterface $groupingKeyGenerator,
        private readonly IpAnonymizerInterface $ipAnonymizer,
        private readonly BotClassifierInterface $botClassifier,
        private readonly TrackingEntityAccessor $entityAccessor,
        private readonly TrackingConsentCheckerInterface $consentChecker,
        private readonly TrackingRateLimiterInterface $rateLimiter,
        private readonly InvalidTrackingEventFactory $invalidEventFactory,
        private readonly InvalidTrackingEventReporterInterface $invalidEventReporter,
        private readonly ?ManagerRegistry $managerRegistry = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?HitClosureToken $closureToken = null,
    ) {
    }

    public function track(Request $request, EntityManagerInterface $em, EventDispatcherInterface $dispatcher): JsonResponse
    {
        $rateLimit = $this->rateLimiter->consume($request, TrackingEndpoint::CREATION);
        if (!$rateLimit->accepted) {
            $this->reportInvalidEvent($request, TrackingEndpoint::CREATION, InvalidTrackingEventReason::RATE_LIMITED);

            return $this->rateLimitedResponse($rateLimit);
        }

        if (!$this->consentChecker->isGranted($request)) {
            $this->reportInvalidEvent($request, TrackingEndpoint::CREATION, InvalidTrackingEventReason::CONSENT_DENIED);

            return new JsonResponse(['error' => 'Tracking consent is required'], JsonResponse::HTTP_FORBIDDEN);
        }

        try {
            $payload = $this->payloadFactory->fromRequest($request);
        } catch (\JsonException $exception) {
            $this->reportInvalidEvent($request, TrackingEndpoint::CREATION, InvalidTrackingEventReason::MALFORMED_JSON);

            return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        } catch (UnsupportedTrackingPayloadException $exception) {
            $this->reportInvalidEvent($request, TrackingEndpoint::CREATION, InvalidTrackingEventReason::UNSUPPORTED_PAYLOAD);

            return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        } catch (\InvalidArgumentException $exception) {
            $this->reportInvalidEvent($request, TrackingEndpoint::CREATION, InvalidTrackingEventReason::INVALID_PAYLOAD);

            return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }

        $calledAt = new \DateTimeImmutable();
        $botClassification = $this->botClassifier->classify($request->headers->get('User-Agent'));
        $bot = $botClassification->bot;
        $groupingKey = $this->groupingKeyGenerator->generate($payload->groupingUrl(), $payload->utm(), $bot);

        try {
            [$pageCall, $hit] = $this->storeHit($em, $request, $payload, $groupingKey, $bot, $calledAt);
        } catch (\Throwable $exception) {
            $this->logger?->error('SEO tracking could not store a hit.', ['exception' => $exception]);

            return new JsonResponse(['error' => 'Database error'], JsonResponse::HTTP_INTERNAL_SERVER_ERROR);
        }

        $dispatcher->dispatch(new PageCallTrackedEvent($pageCall, $hit, $botClassification));

        $hitId = $this->entityAccessor->getHitId($hit);

        return new JsonResponse(['hitId' => $hitId, 'exitToken' => null === $hitId ? null : $this->closureToken?->sign($hitId)]);
    }

    public function exit(Request $request, EntityManagerInterface $em, EventDispatcherInterface $dispatcher): JsonResponse
    {
        $rateLimit = $this->rateLimiter->consume($request, TrackingEndpoint::CLOSURE);
        if (!$rateLimit->accepted) {
            $this->reportInvalidEvent($request, TrackingEndpoint::CLOSURE, InvalidTrackingEventReason::RATE_LIMITED);

            return $this->rateLimitedResponse($rateLimit);
        }

        $content = $request->getContent();
        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            $this->reportInvalidEvent($request, TrackingEndpoint::CLOSURE, InvalidTrackingEventReason::MALFORMED_JSON);

            return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
        }

        if (!str_starts_with(ltrim($content), '{') || !is_array($data)) {
            $this->reportInvalidEvent($request, TrackingEndpoint::CLOSURE, InvalidTrackingEventReason::UNSUPPORTED_PAYLOAD);

            return new JsonResponse(['error' => 'The JSON payload must be an object'], JsonResponse::HTTP_BAD_REQUEST);
        }

        if (!isset($data['hitId']) || (!is_int($data['hitId']) && !is_string($data['hitId']))) {
            $this->reportInvalidEvent($request, TrackingEndpoint::CLOSURE, InvalidTrackingEventReason::INVALID_PAYLOAD);

            return new JsonResponse(['error' => 'Missing or invalid hitId'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $signed = null === $this->closureToken || $this->closureToken->verify($data['hitId'], $data['exitToken'] ?? null);
        $hit = $signed ? $this->findHit($em, $data['hitId']) : null;
        if (null === $hit) {
            $this->reportInvalidEvent($request, TrackingEndpoint::CLOSURE, InvalidTrackingEventReason::UNKNOWN_HIT);

            return new JsonResponse(['error' => 'Unknown hit'], JsonResponse::HTTP_NOT_FOUND);
        }

        if ($this->entityAccessor->isHitClosed($hit)) {
            return new JsonResponse(['status' => 'already_closed']);
        }

        $this->entityAccessor->closeHit($hit, new \DateTimeImmutable());
        $em->flush();

        $dispatcher->dispatch(new PageCallExitEvent($this->entityAccessor->getPageCall($hit), $hit));

        return new JsonResponse(['status' => 'ok']);
    }

    /**
     * @return array{PageCallInterface, PageCallHitInterface}
     */
    private function storeHit(
        EntityManagerInterface $em,
        Request $request,
        TrackingPayload $payload,
        string $groupingKey,
        bool $bot,
        \DateTimeImmutable $calledAt,
    ): array {
        $write = fn (EntityManagerInterface $manager): array => $this->writeHit($manager, $request, $payload, $groupingKey, $bot, $calledAt);

        try {
            return $write($em);
        } catch (UniqueConstraintViolationException $exception) {
            // Another request created the same page call meanwhile: the hit joins it.
            return $write($this->reopenedManager($em) ?? throw $exception);
        }
    }

    /**
     * @return array{PageCallInterface, PageCallHitInterface}
     */
    private function writeHit(
        EntityManagerInterface $em,
        Request $request,
        TrackingPayload $payload,
        string $groupingKey,
        bool $bot,
        \DateTimeImmutable $calledAt,
    ): array {
        // Looked up outside the transaction, which an identifier PostgreSQL refuses would abort.
        $parentHit = null === $payload->parentHitId ? null : $this->findHit($em, $payload->parentHitId);

        $pageCall = $this->findPageCall($em, $payload, $groupingKey, $bot);
        if (null !== $pageCall) {
            return $em->wrapInTransaction(function () use ($em, $request, $payload, $pageCall, $parentHit, $bot, $calledAt): array {
                // Read again under a row lock, so that a call counted by another request meanwhile is kept.
                $em->refresh($pageCall, LockMode::PESSIMISTIC_WRITE);

                return $this->addHit($em, $request, $payload, $pageCall, $parentHit, $bot, $calledAt);
            });
        }

        $pageCall = $this->pageCallFactory->create();
        $this->entityAccessor->initializePageCall($pageCall, $payload, $groupingKey, $bot, $calledAt);
        $em->persist($pageCall);
        $written = $this->addHit($em, $request, $payload, $pageCall, $parentHit, $bot, $calledAt);
        $em->flush();

        return $written;
    }

    /**
     * @return array{PageCallInterface, PageCallHitInterface}
     */
    private function addHit(
        EntityManagerInterface $em,
        Request $request,
        TrackingPayload $payload,
        PageCallInterface $pageCall,
        ?PageCallHitInterface $parentHit,
        bool $bot,
        \DateTimeImmutable $calledAt,
    ): array {
        $this->entityAccessor->registerCall($pageCall, $calledAt);

        $hit = $this->pageCallHitFactory->create();
        $this->entityAccessor->initializeHit(
            $hit,
            $pageCall,
            $payload,
            $payload->referrer,
            $this->truncate($request->headers->get('User-Agent'), 512),
            $this->ipAnonymizer->anonymize($request->getClientIp()),
            $bot,
            $calledAt,
        );

        if (null !== $parentHit) {
            $this->entityAccessor->setParentHit($hit, $parentHit);
        }

        $this->entityAccessor->updateDuration($hit);
        $em->persist($hit);

        return [$pageCall, $hit];
    }

    /**
     * Gives the manager again after a failed flush closed it, or null when no registry knows it.
     */
    private function reopenedManager(EntityManagerInterface $closed): ?EntityManagerInterface
    {
        if (null === $this->managerRegistry) {
            return null;
        }

        $name = array_search($closed, $this->managerRegistry->getManagers(), true);
        $manager = is_string($name) ? $this->managerRegistry->resetManager($name) : null;

        return $manager instanceof EntityManagerInterface ? $manager : null;
    }

    private function findPageCall(
        EntityManagerInterface $em,
        TrackingPayload $payload,
        string $groupingKey,
        bool $bot,
    ): ?PageCallInterface {
        $metadata = $em->getClassMetadata($this->pageCallClass);
        $criteria = $metadata->hasField('groupingKey')
            ? ['groupingKey' => $groupingKey]
            : [
                'url' => $payload->groupingUrl(),
                'campaign' => $payload->campaign,
                'medium' => $payload->medium,
                'source' => $payload->source,
                'term' => $payload->term,
                'content' => $payload->content,
                'bot' => $bot,
            ];

        return $em->getRepository($this->pageCallClass)->findOneBy($criteria);
    }

    private function findHit(EntityManagerInterface $em, int|string $id): ?PageCallHitInterface
    {
        try {
            $hit = $em->getRepository($this->pageCallHitClass)->find($id);
        } catch (DriverException $exception) {
            // SQLSTATE class 22: the identifier column cannot hold this value, so no hit has it.
            if (!str_starts_with((string) $exception->getSQLState(), '22')) {
                throw $exception;
            }

            return null;
        }

        return $hit instanceof PageCallHitInterface ? $hit : null;
    }

    private function truncate(?string $value, int $length): ?string
    {
        return null === $value ? null : mb_substr($value, 0, $length);
    }

    private function rateLimitedResponse(TrackingRateLimitDecision $decision): JsonResponse
    {
        $headers = [];
        if (null !== $decision->limit) {
            $headers['X-RateLimit-Limit'] = (string) $decision->limit;
        }
        if (null !== $decision->remainingTokens) {
            $headers['X-RateLimit-Remaining'] = (string) $decision->remainingTokens;
        }
        if (null !== $decision->retryAfter) {
            $headers['Retry-After'] = $decision->retryAfter->setTimezone(new \DateTimeZone('UTC'))->format('D, d M Y H:i:s \G\M\T');
        }

        return new JsonResponse(
            ['error' => 'Tracking rate limit exceeded'],
            JsonResponse::HTTP_TOO_MANY_REQUESTS,
            $headers,
        );
    }

    private function reportInvalidEvent(
        Request $request,
        TrackingEndpoint $endpoint,
        InvalidTrackingEventReason $reason,
    ): void {
        try {
            $this->invalidEventReporter->report(
                $this->invalidEventFactory->create($request, $endpoint, $reason),
            );
        } catch (\Throwable) {
            // Rejection responses must not expose or depend on observability failures.
        }
    }
}
