<?php

declare(strict_types=1);

require_once __DIR__ . '/../library/autoload.php';

use PleskExt\DnsProviders\Composition\PleskServices;

/**
 * Entry points outside the extension's own pages: a button on every domain,
 * and an entry in the navigation of administrators and resellers.
 *
 * Customers never see either.
 */
final class Modules_DnsProviders_CustomButtons extends pm_Hook_CustomButtons
{
    /**
     * @return list<array<string, mixed>>
     */
    public function getButtons(): array
    {
        $icon = pm_Context::getBaseUrl() . 'images/dns-provider.svg';
        // The navigation has a dark background; the blue icon nearly vanishes
        // there. The white version is drawn thicker for the 16-pixel slot.
        $navigationIcon = pm_Context::getBaseUrl() . 'images/dns-provider-nav.svg';
        $domainButton = [
            'title' => pm_Locale::lmsg('buttonTitle'),
            'description' => pm_Locale::lmsg('buttonHint'),
            'icon' => $icon,
            'link' => pm_Context::getBaseUrl() . 'index.php/index/domain',
            // Plesk adds the domain as site_id and dom_id.
            'contextParams' => true,
            'visibility' => [$this, 'isVisible'],
        ];
        $navigation = [
            'title' => pm_Locale::lmsg('navTitle'),
            'description' => pm_Locale::lmsg('navHint'),
            'icon' => $navigationIcon,
            'link' => pm_Context::getBaseUrl(),
            'visibility' => [$this, 'isVisible'],
        ];

        return [
            $domainButton + [
                'place' => self::PLACE_DOMAIN_PROPERTIES_DYNAMIC,
                'section' => self::SECTION_DOMAIN_PROPS_DYNAMIC_HOSTING,
            ],
            $domainButton + ['place' => self::PLACE_DOMAIN_PROPERTIES],
            $navigation + [
                'place' => self::PLACE_ADMIN_NAVIGATION,
                'section' => self::SECTION_NAV_HOSTING,
            ],
            $navigation + [
                'place' => self::PLACE_RESELLER_NAVIGATION,
                'section' => self::SECTION_NAV_HOSTING,
            ],
        ];
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public function isVisible($options = []): bool
    {
        try {
            return PleskServices::actor()->canAccessExtension();
        } catch (Throwable) {
            // A button must never break the page it would be shown on.
            return false;
        }
    }
}
