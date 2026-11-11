<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Infrastructure\Plesk\Form;

use PleskExt\DnsProviders\Domain\ZoneName;
use Throwable;

/**
 * Reads the name of the domain being created from the data Plesk validates an
 * Add Domain or Add Subscription form with.
 */
final class CreationFormData
{
    /**
     * Where the forms keep the domain name. The Add Domain path was observed on
     * Plesk 18.0.82; the subscription paths follow that form's field names.
     */
    private const PATHS = [
        ['domainName', 'name'],
        ['subscription', 'domainInfo', 'domainName'],
        ['domainInfo', 'domainName'],
    ];

    public static function zoneName(mixed $data): ?ZoneName
    {
        foreach (self::PATHS as $path) {
            $value = self::at($data, $path);

            if (!is_string($value) || trim($value) === '') {
                continue;
            }

            return self::toZoneName($value);
        }

        return null;
    }

    /**
     * @param list<string> $path
     */
    private static function at(mixed $data, array $path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }

            $data = $data[$key];
        }

        return $data;
    }

    private static function toZoneName(string $value): ?ZoneName
    {
        $name = strtolower(rtrim(trim($value), '.'));

        // Plesk names the DNS zone of an internationalized domain in punycode.
        if (preg_match('/[^\x00-\x7f]/', $name) === 1) {
            $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($name) : false;

            if (!is_string($ascii)) {
                return null;
            }

            $name = $ascii;
        }

        try {
            return ZoneName::fromString($name);
        } catch (Throwable) {
            return null;
        }
    }
}
