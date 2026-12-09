<?php

declare(strict_types=1);

namespace Zhortein\SeoTrackingBundle\Tests\Unit\Tracking\Request;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Zhortein\SeoTrackingBundle\Tracking\Request\TrackingPayloadFactory;

final class TrackingPayloadFactoryTest extends TestCase
{
    #[DataProvider('longPageValues')]
    public function testAPageValueLongerThanItsColumnIsShortened(string $field, string $value, string $property, int $length): void
    {
        $payload = (new TrackingPayloadFactory())->fromRequest(new Request(content: json_encode(
            ['url' => 'https://example.test/current', $field => $value],
            JSON_THROW_ON_ERROR,
        )));

        self::assertSame(mb_substr($value, 0, $length), $payload->{$property});
    }

    /**
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function longPageValues(): iterable
    {
        yield 'title' => ['title', str_repeat('é', 300), 'title', 255];
        yield 'UTM value' => ['content', str_repeat('c', 300), 'content', 255];
        yield 'address' => ['url', 'https://example.test/?q='.str_repeat('q', 2100), 'url', 2048];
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
        yield 'negative screen width' => ['{"url":"https://example.test","screen":{"width":-1}}'];
        yield 'invalid optional type' => ['{"url":"https://example.test","campaign":12}'];
        yield 'nested dimensions' => ['{"url":"https://example.test","dimensions":{"tenant":{"id":12}}}'];
        yield 'dimension list' => ['{"url":"https://example.test","dimensions":["tenant"]}'];
        yield 'oversized payload' => [json_encode(['url' => 'https://example.test', 'routeArgs' => ['slug' => str_repeat('x', 40_000)]], JSON_THROW_ON_ERROR)];
    }
}
