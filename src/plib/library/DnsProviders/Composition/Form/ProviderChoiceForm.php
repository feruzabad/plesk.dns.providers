<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Composition\Form;

use PleskExt\DnsProviders\Composition\PleskServices;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\ConnectionCollection;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\ZoneName;
use PleskExt\DnsProviders\Infrastructure\Plesk\Form\CreationFormData;
use PleskExt\DnsProviders\Infrastructure\Plesk\PleskLogger;

final class ProviderChoiceForm extends \pm_Form_SubForm
{
    private ?ZoneName $zoneName = null;

    public function __construct(
        private readonly Actor $actor,
        private readonly ConnectionCollection $connections,
    ) {
        parent::__construct();
    }

    public function init(): void
    {
        $this->setLegend('DNS provider');

        $options = ['' => 'Plesk DNS'];

        foreach ($this->connections as $connection) {
            $options[$connection->id->value] = $connection->label;
        }

        $this->addElement('select', 'dns_providers_connection_id', [
            'label' => 'Host DNS with',
            'multiOptions' => $options,
            'value' => '',
        ]);
        $this->addElement('description', 'dns_providers_connection_hint', [
            'description' => 'Choose a connection to host the new domain on the provider. The domain is added to Plesk first and synchronized immediately.',
            'escape' => false,
            'tag' => '',
        ]);
    }

    /**
     * Plesk validates the sub-form with the data of the whole form. This is
     * the only place the name of the domain being created is visible, and it
     * runs in the same creation task as process().
     *
     * @param mixed $data
     */
    public function isValid($data): bool
    {
        $this->zoneName = CreationFormData::zoneName($data);

        return parent::isValid(is_array($data) ? $data : []);
    }

    public function process(): void
    {
        $value = $this->getValue('dns_providers_connection_id');

        if (!is_string($value) || $value === '') {
            return;
        }

        try {
            if ($this->zoneName === null) {
                // Without the name the choice could bind an unrelated domain.
                PleskLogger::error('The DNS provider choice was ignored: the new domain name could not be determined.');

                return;
            }

            PleskServices::schema();
            $connection = PleskServices::connections()->find(ConnectionId::fromString($value));

            if ($connection === null || !$connection->ownerClientId->equals($this->actor->clientId)) {
                return;
            }

            $pendingBindings = PleskServices::pendingBindings();
            $pendingBindings->add($this->actor->clientId, $connection->id, $this->zoneName);
            $pendingBindings->purge(new \DateTimeImmutable('-1 day'), new \DateTimeImmutable('-30 days'));
        } catch (\Throwable $exception) {
            // A provider choice must never break Plesk's domain creation flow.
            PleskLogger::error('The DNS provider choice could not be stored: ' . $exception->getMessage());
        }
    }
}
