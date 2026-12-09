<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Unit\Tracking\Request;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Zhortein\SeoTrackingBundle\Tracking\Request\TrackingPayloadFactory;
use Zhortein\SeoTrackingBundle\Tracking\Request\UnsupportedTrackingPayloadException;

final class TrackingPayloadFactoryTest extends TestCase
{
    public function testItAcceptsAClassicMinimalPayload(): void
    {
        $payload = (new TrackingPayloadFactory())->fromRequest(new Request(content: json_encode([
            'url' => 'https://example.test/current?utm_source=newsletter',
        ], JSON_THROW_ON_ERROR)));

        self::assertSame('https://example.test/current?utm_source=newsletter', $payload->url);
        self::assertSame($payload->url, $payload->groupingUrl());
        self::assertNull($payload->source);
        self::assertNull($payload->screenWidth);
        self::assertNull($payload->dimensions);
    }

    public function testCanonicalUrlBecomesTheGroupingUrlWithoutLosingTheObservedUrl(): void
    {
        $payload = (new TrackingPayloadFactory())->fromRequest(new Request(content: json_encode([
            'url' => 'https://example.test/current?variant=1',
            'canonicalUrl' => 'https://example.test/current',
            'screen' => ['width' => 1280, 'height' => 720],
            'dimensions' => [
                'plan' => 'professional',
                'authenticated' => true,
            ],
        ], JSON_THROW_ON_ERROR)));

        self::assertSame('https://example.test/current?variant=1', $payload->url);
        self::assertSame('https://example.test/current', $payload->groupingUrl());
        self::assertSame(1280, $payload->screenWidth);
        self::assertSame([
            'authenticated' => true,
            'plan' => 'professional',
        ], $payload->dimensions);
    }

    public function testItDistinguishesUnsupportedRootTypesFromInvalidObjectFields(): void
    {
        $this->expectException(UnsupportedTrackingPayloadException::class);

        (new TrackingPayloadFactory())->fromRequest(new Request(content: '[]'));
    }

    public function testATitleLongerThanItsColumnIsShortened(): void
    {
        $payload = (new TrackingPayloadFactory())->fromRequest(new Request(content: json_encode([
            'url' => 'https://example.test/current',
            'title' => str_repeat('é', 300),
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(str_repeat('é', 255), $payload->title);
    }

    #[DataProvider('longLanguages')]
    public function testALanguageLongerThanItsColumnLosesItsLastSubtags(string $language, ?string $expected): void
    {
        $payload = (new TrackingPayloadFactory())->fromRequest(new Request(content: json_encode([
            'url' => 'https://example.test/current',
            'language' => $language,
        ], JSON_THROW_ON_ERROR)));

        self::assertSame($expected, $payload->language);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function longLanguages(): iterable
    {
        yield 'variant' => ['ca-ES-valencia', 'ca-ES'];
        yield 'singleton left last' => ['en-US-x-twain', 'en-US'];
        yield 'no subtag fits' => ['abcdefghijkl', null];
    }

    #[DataProvider('referrers')]
    public function testOnlyTheHostOfAnotherSiteIsKeptAsReferrer(string $referrer, ?string $expected): void
    {
        $payload = (new TrackingPayloadFactory())->fromRequest(new Request(content: json_encode([
            'url' => 'https://www.example.test/current',
            'referrer' => $referrer,
        ], JSON_THROW_ON_ERROR)));

        self::assertSame($expected, $payload->referrer);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function referrers(): iterable
    {
        yield 'another site' => ['www.Search.example', 'search.example'];
        yield 'the site itself' => ['example.test', null];
        yield 'the site itself written with its final dot' => ['example.test.', null];
        yield 'an address with a path' => ['https://search.example/?q=secret', null];
    }

    #[DataProvider('invalidPayloads')]
    public function testItRejectsMalformedOrInvalidPayloads(string $content): void
    {
        $this->expectException(\JsonException::class);
        if (json_validate($content)) {
            $this->expectException(\InvalidArgumentException::class);
        }

        (new TrackingPayloadFactory())->fromRequest(new Request(content: $content));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'malformed JSON' => ['{'];
        yield 'JSON list' => ['[]'];
        yield 'missing URL' => ['{}'];
        yield 'relative URL' => ['{"url":"/relative"}'];
        yield 'invalid screen' => ['{"url":"https://example.test","screen":"wide"}'];
        yield 'invalid optional type' => ['{"url":"https://example.test","campaign":12}'];
        yield 'nested dimensions' => ['{"url":"https://example.test","dimensions":{"tenant":{"id":12}}}'];
        yield 'dimension list' => ['{"url":"https://example.test","dimensions":["tenant"]}'];
        yield 'oversized payload' => [json_encode(['url' => 'https://example.test', 'routeArgs' => ['slug' => str_repeat('x', 40_000)]], JSON_THROW_ON_ERROR)];
    }
}
