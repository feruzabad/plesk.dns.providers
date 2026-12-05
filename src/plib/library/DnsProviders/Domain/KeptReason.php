<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

/**
 * Why a synchronization leaves a provider record alone.
 */
enum KeptReason: string
{
    /** An apex NS record: the provider manages its own name servers. */
    case ProviderNameserver = 'provider-nameserver';

    /** An address record at the host name of a name server. */
    case NameserverAddress = 'nameserver-address';

    /** Plesk has a record of this type and name that cannot be synchronized. */
    case PanelRecordNotSynchronized = 'panel-record-not-synchronized';
}
