<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Application\Exception;

use InvalidArgumentException;

/**
 * A failure whose text belongs to the user interface.
 *
 * The application layer knows why an operation is refused but no locale. It
 * raises a message key and the parameters of that key; the panel translates
 * it. A key can also be stored on a binding or a sync run, where it is
 * recognizable by STORED_PREFIX and translated when the page is rendered.
 */
final class UserError extends InvalidArgumentException
{
    public const STORED_PREFIX = 'i18n:';

    /**
     * @param array<string, int|string> $parameters
     * @param string|null $storedKey the key to store instead, for a message
     *                               that needs its parameters
     */
    public function __construct(
        public readonly string $messageKey,
        public readonly array $parameters = [],
        private readonly ?string $storedKey = null,
    ) {
        parent::__construct($messageKey);
    }

    /**
     * The text to store in the database so that a later request can translate
     * it. Only a key is stored; parameters are for immediate failures.
     */
    public function storedMessage(): string
    {
        return self::STORED_PREFIX . ($this->storedKey ?? $this->messageKey);
    }

    /**
     * The message key of a stored value, or null for text that is already
     * final (a provider error, for example).
     */
    public static function storedKey(string $text): ?string
    {
        if (!str_starts_with($text, self::STORED_PREFIX)) {
            return null;
        }

        $key = substr($text, strlen(self::STORED_PREFIX));

        return $key === '' ? null : $key;
    }
}
