<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port\Exception;

final class RateLimited extends ProviderException
{
    public function __construct(
        string $message,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message, true);
    }
}
