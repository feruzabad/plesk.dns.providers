<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;

final readonly class IpAddress
{
    private function __construct(
        public string $value,
        public IpVersion $version,
    ) {
    }

    public static function fromString(string $value): self
    {
        $normalized = trim($value);
        $isV4 = filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $isV6 = filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;

        Assertion::true($isV4 || $isV6, 'Expected an IPv4 or IPv6 address.');

        // One textual form per address, so that the panel's and the
        // provider's spelling of the same IPv6 address compare equal
        // (2001:0DB8:0:0::1 and 2001:db8::1).
        $packed = inet_pton($normalized);
        $canonical = $packed === false ? false : inet_ntop($packed);

        return new self(
            $canonical === false ? $normalized : $canonical,
            $isV4 ? IpVersion::V4 : IpVersion::V6,
        );
    }

    public function isV4(): bool
    {
        return $this->version === IpVersion::V4;
    }

    public function isV6(): bool
    {
        return $this->version === IpVersion::V6;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
