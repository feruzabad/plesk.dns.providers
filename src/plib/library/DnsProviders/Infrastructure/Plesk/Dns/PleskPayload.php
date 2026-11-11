<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Dns;

use InvalidArgumentException;

final class PleskPayload
{
    /**
     * @param array<array-key, mixed> $payload
     */
    public static function string(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('Plesk payload key "%s" must be a string.', $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function optionalString(array $payload, string $key, string $default = ''): string
    {
        return array_key_exists($key, $payload) ? self::string($payload, $key) : $default;
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function nullableInt(array $payload, string $key): ?int
    {
        $value = $payload[$key] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf('Plesk payload key "%s" must be an integer or null.', $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     */
    public static function array(array $payload, string $key): array
    {
        $value = $payload[$key] ?? null;

        if (!is_array($value)) {
            throw new InvalidArgumentException(sprintf('Plesk payload key "%s" must be an array.', $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function exists(array $payload, string $key): bool
    {
        return array_key_exists($key, $payload);
    }
}
