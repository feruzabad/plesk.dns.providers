<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk;

use InvalidArgumentException;

final class PleskRow
{
    /**
     * @param array<array-key, mixed> $row
     */
    public static function string(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('Plesk DB column "%s" must be a string.', $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    public static function nullableString(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('Plesk DB column "%s" must be a string or null.', $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    public static function int(array $row, string $key): int
    {
        $value = $row[$key] ?? null;

        if (!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', $value) === 1)) {
            throw new InvalidArgumentException(sprintf('Plesk DB column "%s" must be an integer.', $key));
        }

        return (int) $value;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    public static function nullableInt(array $row, string $key): ?int
    {
        $value = $row[$key] ?? null;

        if ($value === null) {
            return null;
        }

        return self::int($row, $key);
    }
}
