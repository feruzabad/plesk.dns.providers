<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Provider\Cloudflare;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Provider\Cloudflare\CloudflareTxtContent;

/**
 * The cases are what Cloudflare stored for each form on 2026-11-21.
 */
final class CloudflareTxtContentTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function storedContent(): iterable
    {
        yield 'quoted by the dashboard' => ['"v=spf1 -all"', 'v=spf1 -all'];
        yield 'several strings are one value' => ['"part1" "part2"', 'part1part2'];
        yield 'escaped quote' => ['"a\"b"', 'a"b'];
        yield 'escaped backslash' => ['"a\\\\b"', 'a\b'];
        yield 'decimal escape' => ['"a\098c"', 'abc'];
        yield 'quoted spaces are kept' => ['"  padded  "', '  padded  '];
        yield 'empty string' => ['""', ''];
        yield 'unquoted content is the value' => ['v=DMARC1; p=quarantine', 'v=DMARC1; p=quarantine'];
        yield 'unquoted inner quote' => ['a"b', 'a"b'];
        yield 'unquoted backslash' => ['a\b', 'a\b'];
        yield 'text after a quoted string is not split' => ['"one"two', '"one"two'];
        yield 'unterminated string' => ['"open', '"open'];
    }

    #[DataProvider('storedContent')]
    public function testDecodesStoredContent(string $content, string $value): void
    {
        self::assertSame($value, CloudflareTxtContent::decode($content));
    }

    public function testDecodesAStringCloudflareSplitAt255Bytes(): void
    {
        $stored = '"' . str_repeat('a', 255) . '" "' . str_repeat('a', 45) . '"';

        self::assertSame(str_repeat('a', 300), CloudflareTxtContent::decode($stored));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function values(): iterable
    {
        yield 'plain value is quoted' => ['v=spf1 -all', '"v=spf1 -all"'];
        yield 'inner quote is escaped' => ['a"b', '"a\\"b"'];
        yield 'empty value is an empty string' => ['', '""'];
        yield 'leading and trailing spaces are quoted' => ['  padded  ', '"  padded  "'];
        yield 'trailing tab is quoted' => ["value\t", "\"value\t\""];
        yield 'quotes and backslashes are escaped' => [' a"b\c', '" a\"b\\\\c"'];
        yield 'a value starting with a quote is quoted' => ['"x', '"\"x"'];
    }

    #[DataProvider('values')]
    public function testEncodesAValue(string $value, string $content): void
    {
        self::assertSame($content, CloudflareTxtContent::encode($value));
    }

    public function testSplitsAValueInto255ByteStrings(): void
    {
        $value = str_repeat('a', 300);

        self::assertSame(
            '"' . str_repeat('a', 255) . '" "' . str_repeat('a', 45) . '"',
            CloudflareTxtContent::encode($value),
        );
    }

    public function testKeepsAValueUnquotedThatQuotingWouldMakeTooLong(): void
    {
        // 4080 bytes: 4096 in wire format when split at 255 bytes, as
        // Cloudflare splits unquoted content, but 17 strings and 4097 bytes
        // when the strings must end at a character.
        $value = str_repeat('ü', 2040);

        self::assertSame($value, CloudflareTxtContent::encode($value, 4096));
        self::assertSame(4096, CloudflareTxtContent::wireLength($value, 4096));
        self::assertTrue(CloudflareTxtContent::isQuoted(CloudflareTxtContent::encode($value)));
    }

    public function testQuotesAValueThatCloudflareWouldChangeUnquotedEvenWhenTooLong(): void
    {
        // Unquoted, Cloudflare would trim the spaces.
        $value = '  ' . str_repeat('ü', 2039);

        self::assertTrue(CloudflareTxtContent::isQuoted(CloudflareTxtContent::encode($value, 4096)));
        self::assertSame(4097, CloudflareTxtContent::wireLength($value, 4096));
    }

    public function testMeasuresAQuotedValueByItsStrings(): void
    {
        self::assertSame(301, CloudflareTxtContent::wireLength(str_repeat('a', 299), 4096));
        self::assertSame(1, CloudflareTxtContent::wireLength('', 4096));
    }

    public function testDoesNotSplitAMultibyteCharacter(): void
    {
        // 200 * 2 bytes: the first string ends after the 127th "ü".
        $value = str_repeat('ü', 200);

        self::assertSame(
            '"' . str_repeat('ü', 127) . '" "' . str_repeat('ü', 73) . '"',
            CloudflareTxtContent::encode($value),
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function notations(): iterable
    {
        yield 'quoted' => ['"v=spf1 -all"', true];
        yield 'several strings' => ['"part1" "part2"', true];
        yield 'empty string' => ['""', true];
        yield 'unquoted' => ['v=spf1 -all', false];
        yield 'text after a quoted string' => ['"one"two', false];
        yield 'unterminated' => ['"open', false];
        yield 'empty content' => ['', false];
    }

    #[DataProvider('notations')]
    public function testTellsQuotedContentFromUnquoted(string $content, bool $quoted): void
    {
        self::assertSame($quoted, CloudflareTxtContent::isQuoted($content));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function roundTrips(): iterable
    {
        yield 'plain' => ['v=DKIM1; k=rsa; p=MIIBIjANBg'];
        yield 'empty' => [''];
        yield 'looks quoted' => ['"one" "two"'];
        yield 'padded' => ['  spaced  value  '];
        yield 'long padded' => [' ' . str_repeat('x', 600) . ' '];
        yield 'escapes' => [' quote " and backslash \ '];
    }

    #[DataProvider('roundTrips')]
    public function testEveryValueSurvivesARoundTrip(string $value): void
    {
        $content = CloudflareTxtContent::encode($value);

        self::assertSame($value, CloudflareTxtContent::decode($content));
        self::assertTrue(CloudflareTxtContent::isQuoted($content), 'What the extension writes is never format drift.');
    }
}
