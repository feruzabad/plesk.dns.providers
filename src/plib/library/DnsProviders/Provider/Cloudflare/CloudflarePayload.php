<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

use PleskExt\DnsProviders\Port\Exception\ProviderValidationFailed;

final class CloudflarePayload
{
    /**
     * @param array<string, mixed> $payload
     */
    public static function string(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        if (!is_string($value)) {
            throw self::invalid($key, 'string');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function int(array $payload, string $key): int
    {
        $value = $payload[$key] ?? null;

        if (!is_int($value)) {
            throw self::invalid($key, 'integer');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function bool(array $payload, string $key): bool
    {
        $value = $payload[$key] ?? null;

        if (!is_bool($value)) {
            throw self::invalid($key, 'boolean');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function boolOr(array $payload, string $key, bool $default): bool
    {
        return array_key_exists($key, $payload) ? self::bool($payload, $key) : $default;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function data(array $payload): array
    {
        $value = $payload['data'] ?? null;

        if (!is_array($value)) {
            throw self::invalid('data', 'object');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function invalid(string $key, string $expected): ProviderValidationFailed
    {
        return new ProviderValidationFailed(sprintf('Cloudflare payload key "%s" must be a %s.', $key, $expected));
    }
}
