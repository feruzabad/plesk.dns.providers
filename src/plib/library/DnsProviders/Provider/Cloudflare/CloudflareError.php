<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

final readonly class CloudflareError
{
    public function __construct(
        public int $code,
        public string $message,
    ) {
    }
}
