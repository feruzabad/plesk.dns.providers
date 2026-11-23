<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use Assert\Assertion;
use InvalidArgumentException;

final class RecordOptions
{
    /**
     * @param array<string, bool|int|string> $options
     */
    private function __construct(
        private readonly array $options,
    ) {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public static function fromArray(array $options): self
    {
        $validated = [];

        foreach ($options as $name => $value) {
            if (!is_string($name)) {
                throw new InvalidArgumentException('Record option names must be strings.');
            }

            if (!is_bool($value) && !is_int($value) && !is_string($value)) {
                throw new InvalidArgumentException(sprintf('Record option "%s" must be a scalar value.', $name));
            }

            Assertion::regex($name, '/^[a-z][a-z0-9_]*$/');

            $validated[$name] = $value;
        }

        return new self($validated);
    }

    public function withBool(string $name, bool $value): self
    {
        return $this->with($name, $value);
    }

    public function withInt(string $name, int $value): self
    {
        return $this->with($name, $value);
    }

    public function withString(string $name, string $value): self
    {
        return $this->with($name, $value);
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->options);
    }

    public function bool(string $name): bool
    {
        $value = $this->value($name);

        if (!is_bool($value)) {
            throw new InvalidArgumentException(sprintf('Record option "%s" is not a boolean.', $name));
        }

        return $value;
    }

    public function boolOr(string $name, bool $default): bool
    {
        return $this->has($name) ? $this->bool($name) : $default;
    }

    public function int(string $name): int
    {
        $value = $this->value($name);

        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf('Record option "%s" is not an integer.', $name));
        }

        return $value;
    }

    public function intOr(string $name, int $default): int
    {
        return $this->has($name) ? $this->int($name) : $default;
    }

    public function string(string $name): string
    {
        $value = $this->value($name);

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('Record option "%s" is not a string.', $name));
        }

        return $value;
    }

    public function stringOr(string $name, string $default): string
    {
        return $this->has($name) ? $this->string($name) : $default;
    }

    /**
     * @return array<string, bool|int|string>
     */
    public function all(): array
    {
        return $this->options;
    }

    public function equals(self $other): bool
    {
        return $this->fingerprint() === $other->fingerprint();
    }

    public function fingerprint(): string
    {
        $options = $this->options;
        ksort($options);

        return json_encode($options, JSON_THROW_ON_ERROR);
    }

    private function with(string $name, bool|int|string $value): self
    {
        Assertion::regex($name, '/^[a-z][a-z0-9_]*$/');

        $options = $this->options;
        $options[$name] = $value;

        return new self($options);
    }

    private function value(string $name): bool|int|string
    {
        if (!array_key_exists($name, $this->options)) {
            throw new InvalidArgumentException(sprintf('Record option "%s" is not set.', $name));
        }

        return $this->options[$name];
    }
}
