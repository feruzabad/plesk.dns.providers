<?php

declare(strict_types=1);

require_once __DIR__ . '/../library/autoload.php';

use PleskExt\DnsProviders\Composition\Form\ProviderChoiceForm;
use PleskExt\DnsProviders\Composition\PleskServices;
use PleskExt\DnsProviders\Extension;

final class Modules_DnsProviders_Form extends pm_Hook_Form
{
    /**
     * @param string $controller
     * @param string $action
     * @param string $formId
     * @return array<string, pm_Form_SubForm>
     */
    public function getSubForms($controller, $action, $formId)
    {
        if (!in_array($formId, [self::FORM_CREATE_DOMAIN, self::FORM_CREATE_SUBSCRIPTION], true)) {
            return [];
        }

        $actor = PleskServices::actor();

        if (!$actor->canAccessExtension()) {
            return [];
        }

        PleskServices::schema();
        $connections = PleskServices::connections()->listOwnedBy($actor->clientId);

        if ($connections->isEmpty()) {
            return [];
        }

        return [
            Extension::FORM_KEY => new ProviderChoiceForm($actor, $connections),
        ];
    }
}
