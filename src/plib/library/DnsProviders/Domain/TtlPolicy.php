<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;
use PleskExt\DnsProviders\Domain\Exception\InvalidTtl;

final readonly class TtlPolicy
{
    public function __construct(
        public int $minSeconds,
        public int $maxSeconds,
        public bool $autoAllowed,
    ) {
        Assertion::range($minSeconds, 1, 2147483647);
        Assertion::range($maxSeconds, $minSeconds, 2147483647);
    }

    public function validate(Ttl $ttl): void
    {
        if ($ttl->isAuto()) {
            if (!$this->autoAllowed) {
                throw InvalidTtl::autoNotAllowed();
            }

            return;
        }

        $seconds = $ttl->secondsOr($this->minSeconds);

        if ($seconds < $this->minSeconds || $seconds > $this->maxSeconds) {
            throw InvalidTtl::outOfRange($seconds, $this->minSeconds, $this->maxSeconds);
        }
    }
}
