<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

/**
 * Decides which host names of a zone are proxied by the provider.
 *
 * Proxying is set per host name, because a provider proxies all address
 * records of one name or none of them. A name with an explicit choice follows
 * it. Any other name follows the default of the zone, except a name that mail
 * or name service depends on: proxying those breaks them, so they are only
 * proxied by an explicit choice.
 */
final readonly class ProxyPolicy
{
    /** @var array<string, bool> */
    private array $choices;

    /** @var array<string, true> */
    private array $protected;

    /**
     * @param array<string, bool> $choices explicit choices by host name
     * @param list<string> $protected host names that are not proxied by default
     */
    public function __construct(
        public bool $default = false,
        array $choices = [],
        array $protected = [],
    ) {
        $normalized = [];

        foreach ($choices as $name => $proxied) {
            $normalized[self::normalize($name)] = $proxied;
        }

        $this->choices = $normalized;
        $this->protected = array_fill_keys(array_map(self::normalize(...), $protected), true);
    }

    /**
     * The same policy, with these host names kept unproxied unless chosen.
     */
    public function protecting(string ...$names): self
    {
        return new self($this->default, $this->choices, [...array_keys($this->protected), ...array_values($names)]);
    }

    public function isProxied(RecordName $name): bool
    {
        return $this->choices[$name->value] ?? (!$this->isProtected($name) && $this->default);
    }

    public function isProtected(RecordName $name): bool
    {
        return array_key_exists($name->value, $this->protected);
    }

    private static function normalize(string $name): string
    {
        return strtolower(rtrim(trim($name), '.'));
    }
}
