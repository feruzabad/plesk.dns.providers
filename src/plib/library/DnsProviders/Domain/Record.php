<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

abstract class Record
{
    public readonly RecordOptions $options;

    public function __construct(
        public readonly RecordName $name,
        public readonly Ttl $ttl,
        ?RecordOptions $options = null,
    ) {
        $this->options = $options ?? RecordOptions::empty();
    }

    abstract public function type(): RecordType;

    abstract protected function valueFingerprint(): string;

    final public function identityKey(): string
    {
        return sprintf(
            '%s|%s|%s',
            $this->type()->value,
            $this->name->value,
            hash('sha256', $this->valueFingerprint())
        );
    }

    final public function fingerprint(): string
    {
        return sprintf('%s|%s|%s', $this->identityKey(), $this->ttl->fingerprint(), $this->options->fingerprint());
    }
}
