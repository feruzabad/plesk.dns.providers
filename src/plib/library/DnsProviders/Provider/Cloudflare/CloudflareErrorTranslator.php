<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

use PleskExt\DnsProviders\Port\Exception\AccessDenied;
use PleskExt\DnsProviders\Port\Exception\AuthenticationFailed;
use PleskExt\DnsProviders\Port\Exception\ProviderConflict;
use PleskExt\DnsProviders\Port\Exception\ProviderException;
use PleskExt\DnsProviders\Port\Exception\ProviderUnavailable;
use PleskExt\DnsProviders\Port\Exception\ProviderValidationFailed;
use PleskExt\DnsProviders\Port\Exception\RateLimited;
use PleskExt\DnsProviders\Port\Exception\ResourceNotFound;

final class CloudflareErrorTranslator
{
    public function translate(CloudflareResponse $response): ProviderException
    {
        $message = $response->errorMessage();
        $first = $response->errors()->first();
        $code = $first?->code;

        return match (true) {
            $response->statusCode === 401 => new AuthenticationFailed($message),
            $response->statusCode === 403 => new AccessDenied($message),
            $response->statusCode === 404 => new ResourceNotFound($message),
            $response->statusCode === 429 => new RateLimited($message, $response->retryAfterSeconds),
            $response->statusCode >= 500 => new ProviderUnavailable($message, true),
            $code === 81053, $code === 81058 => new ProviderConflict($message),
            default => new ProviderValidationFailed($message),
        };
    }
}
