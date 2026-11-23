<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

final readonly class ClientNode
{
    public function __construct(
        public ClientId $id,
        public ClientType $type,
        public ?ClientId $parentId,
    ) {
    }
}
