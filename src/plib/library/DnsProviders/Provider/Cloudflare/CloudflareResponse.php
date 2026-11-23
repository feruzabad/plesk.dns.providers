<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Provider\Cloudflare;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use PleskExt\DnsProviders\Port\Exception\ProviderUnavailable;

final readonly class CloudflareResponse
{
    /**
     * @param array<string, mixed> $payload
     */
    private function __construct(
        public int $statusCode,
        public array $payload,
        public ?int $retryAfterSeconds,
    ) {
    }

    public static function fromPsrResponse(ResponseInterface $response): self
    {
        $body = (string) $response->getBody();

        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ProviderUnavailable('Cloudflare returned an invalid JSON response.', false, $exception);
        }

        if (!is_array($payload)) {
            throw new ProviderUnavailable('Cloudflare returned a non-object JSON response.');
        }

        /** @var array<string, mixed> $payload */
        $retryAfter = $response->getHeaderLine('Retry-After');
        $retryAfterSeconds = ctype_digit($retryAfter) ? (int) $retryAfter : null;

        return new self($response->getStatusCode(), $payload, $retryAfterSeconds);
    }

    public function isSuccessful(): bool
    {
        return $this->statusCode >= 200
            && $this->statusCode < 300
            && ($this->payload['success'] ?? false) === true;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function result(): array
    {
        $result = $this->payload['result'] ?? [];

        if (!is_array($result)) {
            throw new ProviderUnavailable('Cloudflare response result is not an array.');
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function resultInfo(): array
    {
        $info = $this->payload['result_info'] ?? [];

        if (!is_array($info)) {
            return [];
        }

        /** @var array<string, mixed> $info */
        return $info;
    }

    public function errors(): CloudflareErrorCollection
    {
        $raw = $this->payload['errors'] ?? [];

        if (!is_array($raw)) {
            return new CloudflareErrorCollection();
        }

        $errors = [];

        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }

            $code = $item['code'] ?? null;
            $message = $item['message'] ?? null;

            if (!is_int($code) || !is_string($message)) {
                continue;
            }

            $errors[] = new CloudflareError($code, $message);
        }

        return new CloudflareErrorCollection(...$errors);
    }

    public function errorMessage(): string
    {
        $messages = [];

        foreach ($this->errors() as $error) {
            $messages[] = sprintf('[%d] %s', $error->code, $error->message);
        }

        return $messages === [] ? 'Cloudflare request failed.' : implode('; ', $messages);
    }
}
