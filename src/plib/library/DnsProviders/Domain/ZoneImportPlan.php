<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

/**
 * What importing a provider zone does to the panel zone, and what the first
 * synchronization afterwards would do to the provider zone.
 *
 * An import is meant to leave the provider zone untouched. Records the panel
 * cannot reproduce exactly are therefore listed instead of being approximated.
 */
final readonly class ZoneImportPlan
{
    /**
     * @param list<Record> $toAdd provider records to write into the panel zone
     * @param list<Record> $toRemove panel records the provider zone does not have
     * @param list<Record> $providerChanges provider records the first synchronization
     *                                       will change, because the provider proxies
     *                                       only some address records of one name
     * @param array<string, bool> $proxiedByName the proxy state each host name has at
     *                                           the provider and keeps after the import
     */
    public function __construct(
        public ProviderZone $providerZone,
        public array $toAdd,
        public array $toRemove,
        public array $providerChanges,
        public int $alreadyInPanel,
        public UnsupportedRecordCollection $unsupported,
        public array $proxiedByName = [],
    ) {
    }

    /**
     * True when the panel zone already reproduces the provider zone, so binding
     * cannot add or delete anything at the provider.
     */
    public function isInSync(): bool
    {
        return $this->toAdd === [] && $this->toRemove === [];
    }
}
