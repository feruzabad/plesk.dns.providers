<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit\Application;

use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Application\Exception\UserError;

final class UserErrorTest extends TestCase
{
    public function testAStoredMessageCanBeRecognizedAndTranslatedLater(): void
    {
        $error = new UserError('errorDomainNotFound');

        self::assertSame('i18n:errorDomainNotFound', $error->storedMessage());
        self::assertSame('errorDomainNotFound', UserError::storedKey($error->storedMessage()));
    }

    public function testStoresTheKeyGivenForLaterWhenTheParametersWouldBeLost(): void
    {
        $error = new UserError('errorZoneHasCount', ['count' => 3], 'noteZoneWithoutCount');

        self::assertSame('errorZoneHasCount', $error->messageKey);
        self::assertSame('i18n:noteZoneWithoutCount', $error->storedMessage());
    }

    public function testPlainTextIsNotAStoredMessage(): void
    {
        self::assertNull(UserError::storedKey('The provider said no.'));
        self::assertNull(UserError::storedKey('i18n:'));
    }
}
