<?php

declare(strict_types=1);

require_once __DIR__ . '/../library/autoload.php';

use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\PendingBinding;
use PleskExt\DnsProviders\Extension;
use PleskExt\DnsProviders\Composition\PleskServices;

final class IndexController extends pm_Controller_Action
{
    private ?Actor $actor = null;

    public function init(): void
    {
        parent::init();
        $this->_accessLevel = ['admin', 'reseller'];

        PleskServices::schema();
        $actor = PleskServices::actor();

        if (!$actor->canAccessExtension()) {
            throw new pm_Exception('Permission denied');
        }

        $this->actor = $actor;
        $this->view->assign('pageTitle', Extension::NAME);
        $this->view->assign('baseUrl', pm_Context::getBaseUrl());
        $this->view->assign('actionUrl', pm_Context::getBaseUrl() . 'index.php/index/');
    }

    public function indexAction(): void
    {
        $actor = $this->actor();
        $connections = PleskServices::connections()->listOwnedBy($actor->clientId);
        $bindings = PleskServices::bindings()->listByManagedBy($actor->clientId);
        $domains = PleskServices::domains()->listHostedBy($actor->clientId);
        $failures = $this->creationFailures($actor);
        $imports = $this->importTasks($actor);
        $domainRows = [];

        foreach ($domains as $domain) {
            $binding = $bindings->findByDomainId($domain->id);
            $domainRows[] = [
                'domain' => $domain,
                'binding' => $binding,
                'import' => $binding === null ? ($imports[$domain->id->value] ?? null) : null,
                'creationFailure' => $binding === null ? ($failures[$domain->name->value] ?? null) : null,
                'connection' => $binding === null ? null : $connections->find($binding->connectionId),
            ];
        }

        $leftBehind = [];

        foreach ($bindings as $binding) {
            if ($domains->find($binding->domainId) === null) {
                $leftBehind[] = [
                    'binding' => $binding,
                    'connection' => $connections->find($binding->connectionId),
                ];
            }
        }

        $this->view->assign('connections', $connections->all());
        $this->view->assign('domains', $domainRows);
        $this->view->assign('leftBehind', $leftBehind);
    }

    public function connectionAction(): void
    {
        $form = new pm_Form_Simple();
        $form->addElement('text', 'label', [
            'label' => 'Connection label',
            'required' => true,
            'validators' => [['NotEmpty', true]],
        ]);
        $form->addElement('password', 'api_token', [
            'label' => 'Cloudflare API token',
            'required' => true,
            'validators' => [['NotEmpty', true]],
        ]);
        $form->addElement('description', 'token_hint', [
            'description' => 'The token needs Zone:Read, Zone:Edit, DNS:Read, and DNS:Edit permissions.',
            'escape' => false,
            'tag' => '',
        ]);
        $form->addElement('text', 'account_id', [
            'label' => 'Cloudflare account ID (optional)',
        ]);
        $form->addElement('description', 'account_hint', [
            'description' => 'If the token sees exactly one account, the account is selected automatically.',
            'escape' => false,
            'tag' => '',
        ]);
        $form->addControlButtons([
            'cancelLink' => pm_Context::getBaseUrl(),
        ]);

        if ($this->isPost() && $form->isValid($this->post())) {
            try {
                $connection = PleskServices::addConnection()->add(
                    $this->actor(),
                    $this->formString($form, 'label'),
                    $this->formString($form, 'api_token'),
                    $this->formNullableString($form, 'account_id'),
                );
                pm_View_Status::addInfo(sprintf('Connection "%s" was verified and saved.', $connection->label));
                $this->json(['redirect' => pm_Context::getBaseUrl()]);
            } catch (Throwable $exception) {
                pm_View_Status::addError($exception->getMessage());
            }
        }

        $this->view->assign('form', $form);
    }

    public function bindAction(): void
    {
        $actor = $this->actor();
        $connections = PleskServices::connections()->listOwnedBy($actor->clientId);
        $bindings = PleskServices::bindings()->listByManagedBy($actor->clientId);
        $domains = PleskServices::domains()->listHostedBy($actor->clientId);
        $domainOptions = [];

        foreach ($domains as $domain) {
            if (!$domain->dnsEnabled || $bindings->findByDomainId($domain->id) !== null) {
                continue;
            }

            $domainOptions[$domain->id->value] = $domain->name->value;
        }

        $connectionOptions = [];

        foreach ($connections as $connection) {
            $connectionOptions[$connection->id->value] = $connection->label;
        }

        $form = null;
        $hasOptions = $domainOptions !== [] && $connectionOptions !== [];

        if ($hasOptions) {
            $form = new pm_Form_Simple();
            $form->addElement('select', 'domain_id', [
                'label' => 'Domain',
                'multiOptions' => $domainOptions,
                'required' => true,
            ]);
            $form->addElement('select', 'connection_id', [
                'label' => 'DNS provider connection',
                'multiOptions' => $connectionOptions,
                'required' => true,
            ]);
            $form->addElement('checkbox', 'proxy_web_records', [
                'label' => 'Proxy A/AAAA/CNAME records through Cloudflare',
            ]);
            $form->addControlButtons([
                'cancelLink' => pm_Context::getBaseUrl(),
            ]);

            if ($this->isPost() && $form->isValid($this->post())) {
                try {
                    $domainId = DomainId::fromInt($this->formInt($form, 'domain_id'));
                    $connectionId = ConnectionId::fromString($this->formString($form, 'connection_id'));
                    PleskServices::bindDomain()->bind(
                        $actor,
                        $domainId,
                        $connectionId,
                        $this->formChecked($form, 'proxy_web_records'),
                    );
                    $binding = PleskServices::syncBinding()->syncAsActor($actor, $domainId);

                    if ($binding->status === BindingStatus::Error) {
                        pm_View_Status::addError($binding->lastError ?? 'The domain was bound, but the first sync failed.');
                    } else {
                        pm_View_Status::addInfo('The domain was bound and its DNS zone was synchronized.');
                    }

                    $this->json(['redirect' => pm_Context::getBaseUrl()]);
                } catch (Throwable $exception) {
                    pm_View_Status::addError($exception->getMessage());
                }
            }
        }

        $this->view->assign('form', $form);
        $this->view->assign('hasOptions', $hasOptions);
    }

    public function importAction(): void
    {
        $actor = $this->actor();
        $connections = PleskServices::connections()->listOwnedBy($actor->clientId);
        $bindings = PleskServices::bindings()->listByManagedBy($actor->clientId);
        $domainOptions = [];

        foreach (PleskServices::domains()->listHostedBy($actor->clientId) as $domain) {
            if ($domain->dnsEnabled && $bindings->findByDomainId($domain->id) === null) {
                $domainOptions[$domain->id->value] = $domain->name->value;
            }
        }

        $connectionOptions = [];

        foreach ($connections as $connection) {
            $connectionOptions[$connection->id->value] = $connection->label;
        }

        $this->view->assign('hasOptions', $domainOptions !== [] && $connectionOptions !== []);
        $this->view->assign('form', null);
        $this->view->assign('plan', null);
        $this->view->assign('domainName', null);

        if ($domainOptions === [] || $connectionOptions === []) {
            return;
        }

        $importUrl = pm_Context::getBaseUrl() . 'index.php/index/import';
        $domainParam = $this->_getParam('domain_id');
        $connectionParam = $this->_getParam('connection_id');
        $selected = !$this->isPost()
            && is_string($domainParam) && array_key_exists($domainParam, $domainOptions)
            && is_string($connectionParam) && array_key_exists($connectionParam, $connectionOptions);

        $form = new pm_Form_Simple();

        if ($selected || $this->postValue('confirmed') === '1') {
            // Step 2: show what the import does and ask for confirmation.
            $form->addElement('hidden', 'domain_id', ['value' => $domainParam, 'required' => true]);
            $form->addElement('hidden', 'connection_id', ['value' => $connectionParam, 'required' => true]);
            $form->addElement('hidden', 'proxy_web_records', ['value' => $this->_getParam('proxy') === '1' ? '1' : '0']);
            $form->addElement('hidden', 'confirmed', ['value' => '1']);
            $form->addControlButtons([
                'sendTitle' => 'Import and bind',
                'cancelLink' => $importUrl,
            ]);
        } else {
            // Step 1: choose the domain and the connection that has its zone.
            $form->addElement('select', 'domain_id', [
                'label' => 'Domain',
                'multiOptions' => $domainOptions,
                'required' => true,
            ]);
            $form->addElement('select', 'connection_id', [
                'label' => 'DNS provider connection',
                'multiOptions' => $connectionOptions,
                'required' => true,
            ]);
            $form->addElement('checkbox', 'proxy_web_records', [
                'label' => 'Proxy A/AAAA/CNAME records through Cloudflare',
            ]);
            $form->addControlButtons([
                'sendTitle' => 'Preview import',
                'cancelLink' => pm_Context::getBaseUrl(),
            ]);
        }

        $this->view->assign('form', $form);

        if ($this->isPost() && $form->isValid($this->post())) {
            $domainId = DomainId::fromInt($this->formInt($form, 'domain_id'));
            $connectionId = ConnectionId::fromString($this->formString($form, 'connection_id'));
            $proxy = $this->formChecked($form, 'proxy_web_records');
            $previewUrl = $importUrl . '?' . http_build_query([
                'domain_id' => $domainId->value,
                'connection_id' => $connectionId->value,
                'proxy' => $proxy ? '1' : '0',
            ]);

            if ($this->postValue('confirmed') !== '1') {
                $this->json(['redirect' => $previewUrl]);

                return;
            }

            try {
                // Fails here, not in the background, when the import cannot start.
                PleskServices::importZone()->plan($actor, $domainId, $connectionId, $proxy);
                $this->startImport($actor, $domainId, $domainOptions[(string) $domainId->value] ?? '', $connectionId, $proxy);
            } catch (Throwable $exception) {
                pm_View_Status::addError($exception->getMessage());
                $this->json(['redirect' => $previewUrl]);

                return;
            }

            pm_View_Status::addInfo(
                'The import was started. Its progress and result are shown in the task list of the panel; '
                . 'the domain is bound when the import has finished.',
            );
            $this->json(['redirect' => pm_Context::getBaseUrl()]);

            return;
        }

        if (!$selected) {
            return;
        }

        try {
            $this->view->assign('plan', PleskServices::importZone()->plan(
                $actor,
                DomainId::fromInt((int) $domainParam),
                ConnectionId::fromString($connectionParam),
                $this->_getParam('proxy') === '1',
            ));
            $this->view->assign('domainName', $domainOptions[$domainParam]);
        } catch (Throwable $exception) {
            pm_View_Status::addError($exception->getMessage());
            $this->view->assign('form', null);
        }
    }

    public function domainAction(): void
    {
        $actor = $this->actor();
        $domainId = $this->domainIdFromRequest();
        $domain = PleskServices::domains()->find($domainId);
        $binding = PleskServices::bindings()->findByDomainId($domainId);

        if ($domain === null) {
            throw new pm_Exception('Domain not found');
        }

        $hosted = $domain->hostingProviderClientId->equals($actor->clientId);
        $ownsBinding = $binding !== null && $binding->managedByClientId->equals($actor->clientId);

        // The page is for the domain's hosting provider, and for an account
        // that still has a binding on a domain it no longer hosts.
        if (!$hosted && !$ownsBinding) {
            throw new pm_Exception('Domain not found');
        }

        // A binding of the previous hosting provider is not this account's to
        // see. It is replaced when this account binds the domain.
        $replacesPreviousBinding = $binding !== null && !$ownsBinding;

        if ($replacesPreviousBinding) {
            $binding = null;
        }

        $syncForm = new pm_Form_Simple();
        $syncForm->setAttrib('id', 'dns-providers-sync-form');
        $syncForm->setAction(pm_Context::getBaseUrl() . 'index.php/index/sync');
        $syncForm->addElement('hidden', 'domain_id', ['value' => (string) $domainId->value]);
        $syncForm->addControlButtons([
            'sendTitle' => 'Sync now',
            'cancelHidden' => true,
        ]);

        $unbindForm = new pm_Form_Simple();
        $unbindForm->setAttrib('id', 'dns-providers-unbind-form');
        $unbindForm->setAction(pm_Context::getBaseUrl() . 'index.php/index/unbind');
        $unbindForm->addElement('hidden', 'domain_id', ['value' => (string) $domainId->value]);
        $unbindForm->addElement('checkbox', 'delete_provider_zone', [
            'label' => 'Also delete the zone at the provider. This cannot be undone.',
        ]);
        $unbindForm->addControlButtons([
            'sendTitle' => 'Unbind',
            'cancelHidden' => true,
        ]);

        $proxyForm = new pm_Form_Simple();
        $proxyForm->setAttrib('id', 'dns-providers-proxy-form');
        $proxyForm->setAction(pm_Context::getBaseUrl() . 'index.php/index/proxy');
        $proxyForm->addElement('hidden', 'domain_id', ['value' => (string) $domainId->value]);
        $proxyForm->addElement('checkbox', 'proxy_web_records', [
            'label' => 'Proxy A/AAAA/CNAME records through Cloudflare',
            'value' => $binding?->proxyWebRecords === true ? '1' : '0',
        ]);
        $proxyForm->addControlButtons([
            'sendTitle' => 'Save proxy setting',
            'cancelHidden' => true,
        ]);

        $connection = $binding === null
            ? null
            : PleskServices::connections()->find($binding->connectionId);
        $providerZone = null;

        if ($binding !== null && $hosted) {
            try {
                $providerZone = PleskServices::syncBinding()->providerZoneAsActor($actor, $domainId);
            } catch (Throwable) {
                // The binding status and last error already expose provider failures.
            }
        }

        $this->view->assign('domain', $domain);
        $this->view->assign('binding', $binding);
        $this->view->assign('hosted', $hosted);
        $this->view->assign('replacesPreviousBinding', $replacesPreviousBinding);
        $this->view->assign(
            'creationFailure',
            $binding === null ? ($this->creationFailures($actor)[$domain->name->value] ?? null) : null,
        );
        $this->view->assign('connection', $connection);
        $this->view->assign('providerZone', $providerZone);
        $this->view->assign('syncRuns', PleskServices::syncRuns()->listByDomain($domainId));
        $this->view->assign('syncForm', $syncForm);
        $this->view->assign('unbindForm', $unbindForm);
        $this->view->assign('proxyForm', $proxyForm);
    }

    public function syncAction(): void
    {
        $this->assertPost();

        $form = new pm_Form_Simple();
        $form->addElement('hidden', 'domain_id', ['required' => true]);

        if (!$form->isValid($this->post())) {
            throw new pm_Exception('Invalid request');
        }

        $domainId = DomainId::fromInt($this->formInt($form, 'domain_id'));

        try {
            $binding = PleskServices::syncBinding()->syncAsActor($this->actor(), $domainId);

            if ($binding->status === BindingStatus::Error) {
                pm_View_Status::addError($binding->lastError ?? 'The synchronization failed.');
            } else {
                pm_View_Status::addInfo('The synchronization completed.');
            }
        } catch (Throwable $exception) {
            pm_View_Status::addError($exception->getMessage());
        }

        $this->json(['redirect' => pm_Context::getBaseUrl() . 'index.php/index/domain?id=' . $domainId->value]);
    }

    public function proxyAction(): void
    {
        $this->assertPost();

        $form = new pm_Form_Simple();
        $form->addElement('hidden', 'domain_id', ['required' => true]);
        $form->addElement('checkbox', 'proxy_web_records');

        if (!$form->isValid($this->post())) {
            throw new pm_Exception('Invalid request');
        }

        $domainId = DomainId::fromInt($this->formInt($form, 'domain_id'));

        try {
            PleskServices::configureBinding()->setProxy(
                $this->actor(),
                $domainId,
                $this->formChecked($form, 'proxy_web_records'),
            );
            $binding = PleskServices::syncBinding()->syncAsActor($this->actor(), $domainId);

            if ($binding->status === BindingStatus::Error) {
                pm_View_Status::addError($binding->lastError ?? 'The proxy setting was saved, but synchronization failed.');
            } else {
                pm_View_Status::addInfo('The proxy setting was saved and synchronized.');
            }
        } catch (Throwable $exception) {
            pm_View_Status::addError($exception->getMessage());
        }

        $this->json(['redirect' => pm_Context::getBaseUrl() . 'index.php/index/domain?id=' . $domainId->value]);
    }

    public function unbindAction(): void
    {
        $this->assertPost();

        $form = new pm_Form_Simple();
        $form->addElement('hidden', 'domain_id', ['required' => true]);
        $form->addElement('checkbox', 'delete_provider_zone');

        if (!$form->isValid($this->post())) {
            throw new pm_Exception('Invalid request');
        }

        $domainId = DomainId::fromInt($this->formInt($form, 'domain_id'));
        $deleteZone = $this->formChecked($form, 'delete_provider_zone');

        try {
            PleskServices::unbindDomain()->unbind($this->actor(), $domainId, $deleteZone);
            pm_View_Status::addInfo($deleteZone
                ? 'The domain was unbound and its provider zone was deleted.'
                : 'The domain was unbound. The provider zone was kept.');
        } catch (Throwable $exception) {
            pm_View_Status::addError($exception->getMessage());
            $this->json(['redirect' => pm_Context::getBaseUrl() . 'index.php/index/domain?id=' . $domainId->value]);

            return;
        }

        $this->json(['redirect' => pm_Context::getBaseUrl()]);
    }

    public function removeConnectionAction(): void
    {
        $actor = $this->actor();
        $idParam = $this->isPost() ? $this->postValue('connection_id') : $this->_getParam('id');

        if (!is_string($idParam) || preg_match('/^[a-f0-9]{32}$/', $idParam) !== 1) {
            throw new pm_Exception('Connection not found');
        }

        $connectionId = ConnectionId::fromString($idParam);
        $connection = PleskServices::connections()->listOwnedBy($actor->clientId)->find($connectionId);

        if ($connection === null) {
            throw new pm_Exception('Connection not found');
        }

        $blocking = PleskServices::removeConnection()->blockingBindings($actor, $connectionId);
        $form = null;

        if ($blocking === 0) {
            $form = new pm_Form_Simple();
            $form->addElement('hidden', 'connection_id', ['value' => $connectionId->value, 'required' => true]);
            $form->addControlButtons([
                'sendTitle' => 'Remove connection',
                'cancelLink' => pm_Context::getBaseUrl(),
            ]);

            if ($this->isPost() && $form->isValid($this->post())) {
                try {
                    PleskServices::removeConnection()->remove($actor, $connectionId);
                    pm_View_Status::addInfo(sprintf('Connection "%s" and its stored credentials were removed.', $connection->label));
                } catch (Throwable $exception) {
                    pm_View_Status::addError($exception->getMessage());
                }

                $this->json(['redirect' => pm_Context::getBaseUrl()]);

                return;
            }
        }

        $this->view->assign('connection', $connection);
        $this->view->assign('blocking', $blocking);
        $this->view->assign('form', $form);
    }

    /**
     * The import writes about one record per second, so it runs as a Plesk
     * long task. One import per domain at a time.
     */
    private function startImport(
        Actor $actor,
        DomainId $domainId,
        string $domainName,
        ConnectionId $connectionId,
        bool $proxy,
    ): void {
        $manager = new pm_LongTask_Manager();
        $task = new Modules_DnsProviders_Task_ImportZone();

        foreach ($manager->getTasks([$task->getId()]) as $existing) {
            if ($this->taskParam($existing, Modules_DnsProviders_Task_ImportZone::PARAM_DOMAIN_ID) !== (string) $domainId->value) {
                continue;
            }

            if ($this->isUnfinished($existing)) {
                throw new pm_Exception('An import of this domain is already running.');
            }

            // The result of an earlier import of this domain is replaced.
            $manager->cancel($existing);
        }

        $task->setParams([
            Modules_DnsProviders_Task_ImportZone::PARAM_CLIENT_ID => $actor->clientId->value,
            Modules_DnsProviders_Task_ImportZone::PARAM_DOMAIN_ID => $domainId->value,
            Modules_DnsProviders_Task_ImportZone::PARAM_DOMAIN_NAME => $domainName,
            Modules_DnsProviders_Task_ImportZone::PARAM_CONNECTION_ID => $connectionId->value,
            Modules_DnsProviders_Task_ImportZone::PARAM_PROXY => $proxy,
        ]);
        $manager->start($task);
    }

    /**
     * The latest import this account started per domain: still running, or
     * finished without binding the domain.
     *
     * @return array<int, array{running: bool, progress: int, message: string}>
     */
    private function importTasks(Actor $actor): array
    {
        $imports = [];

        try {
            $tasks = (new pm_LongTask_Manager())->getTasks([(new Modules_DnsProviders_Task_ImportZone())->getId()]);

            foreach ($tasks as $task) {
                $domainId = $this->taskParam($task, Modules_DnsProviders_Task_ImportZone::PARAM_DOMAIN_ID);
                $startedBy = $this->taskParam($task, Modules_DnsProviders_Task_ImportZone::PARAM_CLIENT_ID);
                $running = $this->isUnfinished($task);

                if ($startedBy !== (string) $actor->clientId->value || preg_match('/^\d+$/', $domainId) !== 1) {
                    continue;
                }

                if (!$running && $task->getStatus() !== pm_LongTask_Task::STATUS_ERROR) {
                    continue;
                }

                $imports[(int) $domainId] = [
                    'running' => $running,
                    'progress' => max(0, $task->getProgress()),
                    'message' => $task instanceof Modules_DnsProviders_Task_ImportZone && $task->failureReason() !== ''
                        ? $task->failureReason()
                        : $task->statusMessage(),
                ];
            }
        } catch (Throwable) {
            // The list of domains must not depend on Plesk's task queue.
            return [];
        }

        return $imports;
    }

    private function isUnfinished(pm_LongTask_Task $task): bool
    {
        return in_array(
            $task->getStatus(),
            [pm_LongTask_Task::STATUS_NOT_STARTED, pm_LongTask_Task::STATUS_RUNNING],
            true,
        );
    }

    /**
     * Plesk may hand stored parameters back as strings.
     */
    private function taskParam(pm_LongTask_Task $task, string $name): string
    {
        $value = $task->getParam($name);

        return is_scalar($value) ? (string) $value : '';
    }

    private function actor(): Actor
    {
        if ($this->actor === null) {
            throw new pm_Exception('Permission denied');
        }

        return $this->actor;
    }

    /**
     * Latest failed creation-time provider choice per zone name.
     *
     * @return array<string, PendingBinding>
     */
    private function creationFailures(Actor $actor): array
    {
        $failures = [];

        foreach (PleskServices::pendingBindings()->listFailed($actor->clientId) as $failure) {
            $failures[$failure->zoneName->value] ??= $failure;
        }

        return $failures;
    }

    private function domainIdFromRequest(): DomainId
    {
        $id = $this->_getParam('id');

        if (!is_int($id) && !(is_string($id) && preg_match('/^\d+$/', $id) === 1)) {
            throw new pm_Exception('Domain not found');
        }

        return DomainId::fromInt((int) $id);
    }

    private function request(): \Zend_Controller_Request_Http
    {
        $request = $this->getRequest();

        if (!$request instanceof \Zend_Controller_Request_Http) {
            throw new pm_Exception('Invalid request');
        }

        return $request;
    }

    private function isPost(): bool
    {
        return $this->request()->isPost();
    }

    /**
     * @return array<array-key, mixed>
     */
    private function post(): array
    {
        $post = $this->request()->getPost();

        return is_array($post) ? $post : [];
    }

    private function postValue(string $name): ?string
    {
        $value = $this->post()[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    private function assertPost(): void
    {
        if (!$this->isPost()) {
            throw new pm_Exception('Invalid request');
        }
    }

    private function formString(pm_Form_Simple $form, string $name): string
    {
        $value = $form->getValue($name);

        if (!is_string($value)) {
            throw new pm_Exception('Invalid form value.');
        }

        return $value;
    }

    private function formNullableString(pm_Form_Simple $form, string $name): ?string
    {
        $value = $form->getValue($name);

        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value)) {
            throw new pm_Exception('Invalid form value.');
        }

        return $value;
    }

    private function formInt(pm_Form_Simple $form, string $name): int
    {
        $value = $form->getValue($name);

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new pm_Exception('Invalid form value.');
    }

    private function formChecked(pm_Form_Simple $form, string $name): bool
    {
        $value = $form->getValue($name);

        return $value === '1' || $value === 1 || $value === true;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload): void
    {
        /** @phpstan-ignore-next-line Plesk's helper broker stub does not expose json(). */
        $this->_helper->json($payload);
    }
}
