<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

/**
 * The content of a Cloudflare TXT record in zone-file notation.
 *
 * Cloudflare keeps TXT content as it was written: plain text, which it trims,
 * or quoted character strings of at most 255 bytes each (RFC 1035), which is
 * what its dashboard writes and what it splits longer quoted strings into.
 * Several strings are one value. Observed 2026-11-21.
 */
final class CloudflareTxtContent
{
    private const STRING_BYTES = 255;

    /**
     * The value of stored content. Content that is not a sequence of quoted
     * strings is the value itself.
     */
    public static function decode(string $content): string
    {
        $strings = self::quotedStrings($content);

        return $strings === null ? $content : implode('', $strings);
    }

    /**
     * Whether the content is a sequence of quoted strings, the notation the
     * Cloudflare dashboard writes and expects.
     */
    public static function isQuoted(string $content): bool
    {
        return self::quotedStrings($content) !== null;
    }

    /**
     * Content that Cloudflare stores without changing the value: quoted, as
     * its dashboard writes it. Unquoted content gets a dashboard notice that
     * TXT content must be quoted, and loses surrounding spaces.
     *
     * Quoted strings end at a character, so a long multibyte value can need
     * one string more than Cloudflare's own split of unquoted content at 255
     * bytes. When that string would take the value over the limit, a value
     * Cloudflare keeps unquoted is written unquoted.
     *
     * @param int|null $maxWireLength the longest value the provider accepts
     */
    public static function encode(string $value, ?int $maxWireLength = null): string
    {
        $chunks = self::chunks($value);

        if (
            $maxWireLength !== null
            && self::quotedWireLength($chunks) > $maxWireLength
            && self::keepsUnquoted($value)
        ) {
            return $value;
        }

        $strings = [];

        foreach ($chunks as $chunk) {
            $strings[] = '"' . addcslashes($chunk, '"\\') . '"';
        }

        return implode(' ', $strings);
    }

    /**
     * The length in DNS wire format of the value as encode() writes it.
     */
    public static function wireLength(string $value, ?int $maxWireLength = null): int
    {
        $content = self::encode($value, $maxWireLength);

        if (self::isQuoted($content)) {
            return self::quotedWireLength(self::chunks($value));
        }

        // Cloudflare splits unquoted content into strings of 255 bytes.
        $bytes = strlen($value);

        return $bytes + max(1, intdiv($bytes + self::STRING_BYTES - 1, self::STRING_BYTES));
    }

    /**
     * Whether Cloudflare stores the value unquoted as it is.
     */
    private static function keepsUnquoted(string $value): bool
    {
        return $value !== '' && $value === trim($value) && !str_starts_with($value, '"');
    }

    /**
     * @param list<string> $chunks
     */
    private static function quotedWireLength(array $chunks): int
    {
        $length = 0;

        foreach ($chunks as $chunk) {
            $length += strlen($chunk) + 1;
        }

        return $length;
    }

    /**
     * @return list<string>|null the strings, or null when the content is not
     *                           a sequence of quoted strings
     */
    private static function quotedStrings(string $content): ?array
    {
        $length = strlen($content);
        $position = 0;
        $strings = [];

        while (true) {
            while ($position < $length && ($content[$position] === ' ' || $content[$position] === "\t")) {
                $position++;
            }

            if ($position >= $length) {
                return $strings === [] ? null : $strings;
            }

            if ($content[$position] !== '"') {
                return null;
            }

            $position++;
            $string = '';
            $closed = false;

            while ($position < $length) {
                $character = $content[$position];

                if ($character === '"') {
                    $closed = true;
                    $position++;
                    break;
                }

                if ($character !== '\\') {
                    $string .= $character;
                    $position++;
                    continue;
                }

                // \DDD is a byte in decimal; any other escaped character
                // stands for itself.
                if (preg_match('/\G\d{3}/', $content, $digits, 0, $position + 1) === 1) {
                    $byte = (int) $digits[0];

                    if ($byte > 255) {
                        return null;
                    }

                    $string .= chr($byte);
                    $position += 4;
                    continue;
                }

                if ($position + 1 >= $length) {
                    return null;
                }

                $string .= $content[$position + 1];
                $position += 2;
            }

            if (!$closed) {
                return null;
            }

            $strings[] = $string;
        }
    }

    /**
     * The value in pieces of at most 255 bytes that do not split a character.
     *
     * @return list<string>
     */
    private static function chunks(string $value): array
    {
        $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);

        if ($characters === false) {
            // Not UTF-8: every byte is a character.
            $characters = $value === '' ? [] : str_split($value);
        }

        $chunks = [];
        $current = '';

        foreach ($characters as $character) {
            if (strlen($current) + strlen($character) > self::STRING_BYTES) {
                $chunks[] = $current;
                $current = '';
            }

            $current .= $character;
        }

        $chunks[] = $current;

        return $chunks;
    }
}
