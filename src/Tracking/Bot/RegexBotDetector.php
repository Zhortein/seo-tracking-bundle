<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tracking\Bot;

use Jaybizzle\CrawlerDetect\CrawlerDetect;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Names the families it knows, and leaves other crawlers to jaybizzle/crawler-detect, whose exclusions keep phones such as CUBOT human.
 */
final readonly class RegexBotDetector implements BotClassifierInterface, BotDetectorInterface
{
    /**
     * @var list<array{pattern: string, category: string, identifier: string}>
     */
    private const RULES = [
        [
            'pattern' => '/Googlebot|bingbot|DuckDuckBot|Baiduspider|YandexBot|Applebot/i',
            'category' => 'search_engine',
            'identifier' => 'search-crawler',
        ],
        [
            'pattern' => '/facebookexternalhit|Twitterbot|LinkedInBot|Slackbot|Discordbot|WhatsApp/i',
            'category' => 'social_preview',
            'identifier' => 'social-preview',
        ],
        [
            'pattern' => '/UptimeRobot|Pingdom|StatusCake|Better Uptime/i',
            'category' => 'monitoring',
            'identifier' => 'uptime-monitor',
        ],
    ];

    public function __construct(private ?RequestStack $requestStack = null)
    {
    }

    public function isBot(?string $userAgent): bool
    {
        return $this->classify($userAgent)->bot;
    }

    public function classify(?string $userAgent): BotClassification
    {
        $crawlerDetect = new CrawlerDetect($this->headers($userAgent));
        $agent = (string) $crawlerDetect->getUserAgent();

        foreach (self::RULES as $rule) {
            if (1 === preg_match($rule['pattern'], $agent)) {
                return BotClassification::robot('regex-default', $rule['category'], $rule['identifier']);
            }
        }

        if ($crawlerDetect->isCrawler()) {
            return BotClassification::robot('regex-default', 'crawler', 'generic-crawler');
        }

        return BotClassification::human('regex-default');
    }

    /**
     * Gives the headers of the current request when it sent this User-Agent, since a crawler may name itself in another header such as From.
     *
     * @return array<list<string|null>>
     */
    private function headers(?string $userAgent): array
    {
        $headers = ['user-agent' => [$userAgent ?? '']];
        $request = $this->requestStack?->getCurrentRequest();
        if (null !== $request && $request->headers->get('User-Agent') === $userAgent) {
            return $request->headers->all() + $headers;
        }

        // A list of headers is always given: crawler-detect reads $_SERVER without one.
        return $headers;
    }
}
