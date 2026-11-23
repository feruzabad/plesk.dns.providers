<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Port\Exception;

/**
 * The provider did not answer at all: it could not be reached, or it did not
 * respond in time. Waiting for it again right away would take as long.
 */
final class ProviderUnreachable extends ProviderUnavailable
{
}
