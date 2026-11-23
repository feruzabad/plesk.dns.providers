<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port;

use PleskExt\DnsProviders\Domain\BindingId;

/**
 * The explicit proxy choices of a binding, by host name.
 */
interface RecordProxyRepository
{
    /**
     * @return array<string, bool>
     */
    public function choices(BindingId $bindingId): array;

    /**
     * @param array<string, bool> $choices replaces every stored choice of the binding
     */
    public function replace(BindingId $bindingId, array $choices): void;
}
