<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;
use InvalidArgumentException;

final class HttpsRecord extends Record
{
    /**
     * Registered SvcParamKeys in their RFC 9460 order.
     */
    private const KEY_ORDER = [
        'mandatory' => 0,
        'alpn' => 1,
        'no-default-alpn' => 2,
        'port' => 3,
        'ipv4hint' => 4,
        'ech' => 5,
        'ipv6hint' => 6,
    ];

    /**
     * The service parameters in canonical form: ordered by key, values
     * unquoted unless they need quoting, a key without a value written bare.
     */
    public readonly string $parameters;

    public function __construct(
        RecordName $name,
        Ttl $ttl,
        public readonly int $priority,
        public readonly DomainName $target,
        string $parameters,
        ?RecordOptions $options = null,
    ) {
        Assertion::range($priority, 0, 65535);
        Assertion::maxLength($parameters, 2048);

        $this->parameters = self::canonicalParameters($parameters);

        parent::__construct($name, $ttl, $options);
    }

    /**
     * Panels and providers write the same parameters differently, for example
     * `alpn=h2,h3` and `alpn="h2,h3"`, or in another order. The canonical form
     * makes equal records compare equal.
     */
    public static function canonicalParameters(string $parameters): string
    {
        $parameters = trim($parameters);

        if ($parameters === '') {
            return '';
        }

        $matched = preg_match_all(
            '/\G\s*([A-Za-z0-9-]+)(?:=(?:"((?:[^"\\\\]|\\\\.)*)"|([^\s"]*)))?(?=\s|$)/',
            $parameters,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        );
        $consumed = 0;
        $keys = [];
        $pairs = [];

        foreach ($matched === false ? [] : $matches as $match) {
            $consumed += strlen($match[0]);
            $key = strtolower($match[1]);

            if (in_array($key, $keys, true)) {
                throw new InvalidArgumentException(sprintf('The HTTPS parameter "%s" is given more than once.', $key));
            }

            $keys[] = $key;
            $pairs[] = [self::keyNumber($key), $key, $match[2] ?? $match[3] ?? ''];
        }

        if ($consumed !== strlen($parameters)) {
            throw new InvalidArgumentException(sprintf('Invalid HTTPS parameters "%s".', $parameters));
        }

        sort($pairs);

        $canonical = [];

        foreach ($pairs as [, $key, $value]) {
            $canonical[] = match (true) {
                $value === '' => $key,
                preg_match('/[\\s"\\\\]/', $value) === 1 => sprintf('%s="%s"', $key, $value),
                default => $key . '=' . $value,
            };
        }

        return implode(' ', $canonical);
    }

    private static function keyNumber(string $key): int
    {
        if (array_key_exists($key, self::KEY_ORDER)) {
            return self::KEY_ORDER[$key];
        }

        if (preg_match('/^key(\d{1,5})$/', $key, $match) === 1) {
            return (int) $match[1];
        }

        return 65536;
    }

    public function type(): RecordType
    {
        return RecordType::HTTPS;
    }

    protected function valueFingerprint(): string
    {
        return sprintf('%d|%s|%s', $this->priority, $this->target->value, $this->parameters);
    }
}
