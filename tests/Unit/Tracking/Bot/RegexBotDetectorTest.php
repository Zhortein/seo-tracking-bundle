<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Unit\Tracking\Bot;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Zhortein\SeoTrackingBundle\Tracking\Bot\RegexBotDetector;

final class RegexBotDetectorTest extends TestCase
{
    /**
     * @return iterable<string, array{?string}>
     */
    public static function humanUserAgents(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'whitespace' => ['  '];
        yield 'malformed bytes' => ["\0\1\2"];
        yield 'browser' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/150.0'];
        yield 'phone whose model contains "bot"' => ['Mozilla/5.0 (Linux; Android 12; CUBOT KingKong 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36'];
    }

    #[DataProvider('humanUserAgents')]
    public function testHumanAndUnusableUserAgentsRemainHuman(?string $userAgent): void
    {
        $detector = new RegexBotDetector();
        $classification = $detector->classify($userAgent);

        self::assertFalse($classification->bot);
        self::assertFalse($detector->isBot($userAgent));
        self::assertSame('regex-default', $classification->classifier);
        self::assertNull($classification->category);
        self::assertNull($classification->identifier);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function robotUserAgents(): iterable
    {
        yield 'search engine' => [
            'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'search_engine',
            'search-crawler',
        ];
        yield 'social preview' => [
            'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
            'social_preview',
            'social-preview',
        ];
        yield 'monitoring' => [
            'Mozilla/5.0 (compatible; UptimeRobot/2.0; http://www.uptimerobot.com/)',
            'monitoring',
            'uptime-monitor',
        ];
        yield 'generic crawler' => [
            'ExampleSpider/1.0',
            'crawler',
            'generic-crawler',
        ];
        yield 'command-line client' => [
            'curl/8.4.0',
            'crawler',
            'generic-crawler',
        ];
    }

    #[DataProvider('robotUserAgents')]
    public function testKnownRobotFamiliesAreExplainable(
        string $userAgent,
        string $expectedCategory,
        string $expectedIdentifier,
    ): void {
        $detector = new RegexBotDetector();
        $classification = $detector->classify($userAgent);

        self::assertTrue($classification->bot);
        self::assertTrue($detector->isBot($userAgent));
        self::assertSame('regex-default', $classification->classifier);
        self::assertSame($expectedCategory, $classification->category);
        self::assertSame($expectedIdentifier, $classification->identifier);
    }

    public function testTheClientHintsOfABrowserKeepItHuman(): void
    {
        $browser = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36 Edg/140.0.0.0';
        $requestStack = new RequestStack();
        $requestStack->push(new Request(server: [
            'HTTP_USER_AGENT' => $browser,
            'HTTP_SEC_CH_UA' => '"Microsoft Edge";v="140", "Chromium";v="140", "Not=A?Brand";v="24"',
        ]));

        self::assertFalse((new RegexBotDetector($requestStack))->isBot($browser));
    }

    public function testACrawlerNamedInAnotherHeaderOfTheRequestIsFound(): void
    {
        $browser = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
        $requestStack = new RequestStack();
        $requestStack->push(new Request(server: ['HTTP_USER_AGENT' => $browser, 'HTTP_FROM' => 'googlebot(at)googlebot.com']));

        $classification = (new RegexBotDetector($requestStack))->classify($browser);

        self::assertTrue($classification->bot);
        self::assertSame('search_engine', $classification->category);
    }
}
