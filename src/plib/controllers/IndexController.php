<?php

declare(strict_types=1);

require_once __DIR__ . '/../library/autoload.php';

use PleskExt\DnsProviders\Application\Exception\UserError;
use PleskExt\DnsProviders\Domain\AaaaRecord;
use PleskExt\DnsProviders\Domain\Actor;
use PleskExt\DnsProviders\Domain\ARecord;
use PleskExt\DnsProviders\Domain\BindingStatus;
use PleskExt\DnsProviders\Domain\CaaRecord;
use PleskExt\DnsProviders\Domain\CnameRecord;
use PleskExt\DnsProviders\Domain\ConnectionId;
use PleskExt\DnsProviders\Domain\DomainBinding;
use PleskExt\DnsProviders\Domain\DomainId;
use PleskExt\DnsProviders\Domain\DsRecord;
use PleskExt\DnsProviders\Domain\HttpsRecord;
use PleskExt\DnsProviders\Domain\KeptReason;
use PleskExt\DnsProviders\Domain\MxRecord;
use PleskExt\DnsProviders\Domain\NsRecord;
use PleskExt\DnsProviders\Domain\PendingBinding;
use PleskExt\DnsProviders\Domain\ProxyHost;
use PleskExt\DnsProviders\Domain\PtrRecord;
use PleskExt\DnsProviders\Domain\Record;
use PleskExt\DnsProviders\Domain\RecordPlan;
use PleskExt\DnsProviders\Domain\SrvRecord;
use PleskExt\DnsProviders\Domain\TlsaRecord;
use PleskExt\DnsProviders\Domain\TxtRecord;
use PleskExt\DnsProviders\Domain\ZoneImportPlan;
use PleskExt\DnsProviders\Extension;
use PleskExt\DnsProviders\Composition\PleskServices;

final class IndexController extends pm_Controller_Action
{
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    private ?Actor $actor = null;

    public function init(): void
    {
        parent::init();
        $this->_accessLevel = ['admin', 'reseller'];

        PleskServices::schema();
        $actor = PleskServices::actor();

        if (!$actor->canAccessExtension()) {
            throw new pm_Exception(self::lmsg('permissionDenied'));
        }

        $this->actor = $actor;
        $this->view->assign('pageTitle', self::lmsg('title'));
        $this->view->assign('baseUrl', pm_Context::getBaseUrl());
        $this->view->assign('actionUrl', $this->actionUrl(''));
        $tabs = [
            ['title' => self::lmsg('tabDomains'), 'action' => 'index'],
            ['title' => self::lmsg('tabConnections'), 'action' => 'connections'],
        ];

        if ($actor->isAdmin()) {
            // The DNS backend is a server-wide setting; only an administrator
            // can change it.
            $tabs[] = ['title' => self::lmsg('tabSetup'), 'action' => 'setup'];
        }

        $this->view->assign('tabs', $tabs);
    }

    public function indexAction(): void
    {
        $this->view->assign('list', $this->domainList());
        $this->view->assign('backendWarning', $this->backendWarning());
        $this->view->assign('canConfigureBackend', $this->actor()->isAdmin());
    }

    public function indexDataAction(): void
    {
        $this->json($this->domainList()->fetchData());
    }

    public function connectionsAction(): void
    {
        $this->view->assign('list', $this->connectionList());
    }

    public function connectionsDataAction(): void
    {
        $this->json($this->connectionList()->fetchData());
    }

    public function setupAction(): void
    {
        if (!$this->actor()->isAdmin()) {
            throw new pm_Exception(self::lmsg('permissionDenied'));
        }

        $backend = PleskServices::dnsBackend();
        $active = $backend->isCustomActive();
        $owned = $backend->isOwnedBy(Extension::ID);
        $form = null;

        if (!$active) {
            $form = new pm_Form_Simple();
            $form->addControlButtons([
                'sendTitle' => self::lmsg('setupButton'),
                'cancelLink' => $this->actionUrl('index'),
            ]);

            if ($this->isPost() && $form->isValid($this->post())) {
                try {
                    // Checked again after the POST: another integration may
                    // have claimed the backend while this page was open.
                    if ($backend->isCustomActive()) {
                        pm_View_Status::addError(self::lmsg('setupOwnedByOther'));
                    } else {
                        $backend->enableFor(Extension::ID);
                        pm_View_Status::addInfo(self::lmsg('setupDone'));
                    }
                } catch (Throwable $exception) {
                    pm_View_Status::addError($this->userMessage($exception));
                }

                $this->json(['redirect' => $this->actionUrl('setup')]);

                return;
            }
        }

        $state = match (true) {
            !$active => 'not-enabled',
            $owned => 'owned',
            default => 'other',
        };

        $this->view->assign('backendState', $state);
        $this->view->assign('backendScript', $backend->activeScript());
        $this->view->assign('form', $form);
    }

    public function connectionAction(): void
    {
        $this->subPage(self::lmsg('addConnectionTitle'), 'connections');

        $form = new pm_Form_Simple();
        $form->addElement('text', 'label', [
            'label' => self::lmsg('fieldLabel'),
            'required' => true,
            'validators' => [['NotEmpty', true]],
        ]);
        $form->addElement('password', 'api_token', [
            'label' => self::lmsg('fieldApiToken'),
            'required' => true,
            'validators' => [['NotEmpty', true]],
        ]);
        $form->addElement('text', 'account_id', [
            'label' => self::lmsg('fieldAccountId'),
            'description' => self::lmsg('fieldAccountIdHint'),
        ]);
        $form->addControlButtons([
            'cancelLink' => $this->actionUrl('connections'),
        ]);

        if ($this->isPost() && $form->isValid($this->post())) {
            try {
                $connection = PleskServices::addConnection()->add(
                    $this->actor(),
                    $this->formString($form, 'label'),
                    $this->formString($form, 'api_token'),
                    $this->formNullableString($form, 'account_id'),
                );
                pm_View_Status::addInfo(self::lmsg('connectionSaved', ['label' => $connection->label]));
                $this->json(['redirect' => $this->actionUrl('connections')]);
            } catch (Throwable $exception) {
                $this->formError($this->userMessage($exception));
            }
        }

        $this->view->assign('form', $form);
    }

    public function bindAction(): void
    {
        $this->subPage(self::lmsg('bindTitle'));

        $actor = $this->actor();
        [$domainOptions, $connectionOptions] = $this->bindOptions($actor);
        $form = null;
        $hasOptions = $domainOptions !== [] && $connectionOptions !== [];

        if ($hasOptions) {
            $form = new pm_Form_Simple();
            $form->addElement('select', 'domain_id', [
                'label' => self::lmsg('fieldDomain'),
                'multiOptions' => $domainOptions,
                'value' => $this->preselectedDomain($domainOptions),
                'required' => true,
            ]);
            $form->addElement('select', 'connection_id', [
                'label' => self::lmsg('fieldConnection'),
                'multiOptions' => $connectionOptions,
                'required' => true,
            ]);
            $form->addElement('checkbox', 'proxy_web_records', [
                'label' => self::lmsg('fieldProxyDefault'),
                'description' => self::lmsg('fieldProxyDefaultHint'),
            ]);
            $form->addElement('checkbox', 'replace_provider_records', [
                'label' => self::lmsg('fieldReplaceProviderRecords'),
                'description' => self::lmsg('fieldReplaceProviderRecordsHint'),
            ]);
            $form->addControlButtons([
                'sendTitle' => self::lmsg('bindButton'),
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
                        replaceProviderRecords: $this->formChecked($form, 'replace_provider_records'),
                    );
                    $binding = PleskServices::syncBinding()->syncAsActor($actor, $domainId);

                    if ($binding->status === BindingStatus::Error) {
                        pm_View_Status::addError($this->storedMessageOr($binding->lastError, 'bindFirstSyncFailed'));
                    } else {
                        pm_View_Status::addInfo(self::lmsg('bindDone'));
                    }

                    $this->json(['redirect' => pm_Context::getBaseUrl()]);
                } catch (UserError $error) {
                    // An existing provider zone whose records binding would
                    // replace: offer the import that keeps them.
                    $importLink = $error->messageKey === 'errorProviderZoneHasRecords'
                        ? $this->importPreviewUrl(
                            DomainId::fromInt($this->formInt($form, 'domain_id')),
                            ConnectionId::fromString($this->formString($form, 'connection_id')),
                            $this->formChecked($form, 'proxy_web_records'),
                        )
                        : null;
                    $this->formError($this->userMessage($error), $importLink, self::lmsg('bindImportInstead'));
                } catch (Throwable $exception) {
                    $this->formError($this->userMessage($exception));
                }
            }
        }

        $this->view->assign('form', $form);
        $this->view->assign('hasOptions', $hasOptions);
    }

    public function importAction(): void
    {
        $this->subPage(self::lmsg('importTitle'));

        $actor = $this->actor();
        [$domainOptions, $connectionOptions] = $this->bindOptions($actor);

        $this->view->assign('hasOptions', $domainOptions !== [] && $connectionOptions !== []);
        $this->view->assign('form', null);
        $this->view->assign('plan', null);
        $this->view->assign('list', null);

        if ($domainOptions === [] || $connectionOptions === []) {
            return;
        }

        $importUrl = $this->actionUrl('import');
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
                'sendTitle' => self::lmsg('importConfirmButton'),
                'cancelLink' => $importUrl,
            ]);
        } else {
            // Step 1: choose the domain and the connection that has its zone.
            $form->addElement('select', 'domain_id', [
                'label' => self::lmsg('fieldDomain'),
                'multiOptions' => $domainOptions,
                'value' => $this->preselectedDomain($domainOptions),
                'required' => true,
            ]);
            $form->addElement('select', 'connection_id', [
                'label' => self::lmsg('fieldConnection'),
                'multiOptions' => $connectionOptions,
                'required' => true,
            ]);
            $form->addElement('checkbox', 'proxy_web_records', [
                'label' => self::lmsg('fieldProxyDefault'),
                'description' => self::lmsg('importProxyHint'),
            ]);
            $form->addControlButtons([
                'sendTitle' => self::lmsg('importPreviewButton'),
                'cancelLink' => pm_Context::getBaseUrl(),
            ]);
        }

        $this->view->assign('form', $form);

        if ($this->isPost() && $form->isValid($this->post())) {
            $domainId = DomainId::fromInt($this->formInt($form, 'domain_id'));
            $connectionId = ConnectionId::fromString($this->formString($form, 'connection_id'));
            $proxy = $this->formChecked($form, 'proxy_web_records');
            $previewUrl = $this->importPreviewUrl($domainId, $connectionId, $proxy);

            if ($this->postValue('confirmed') !== '1') {
                $this->json(['redirect' => $previewUrl]);

                return;
            }

            try {
                // Fails here, not in the background, when the import cannot start.
                PleskServices::importZone()->plan($actor, $domainId, $connectionId, $proxy);
                $this->startImport($actor, $domainId, $domainOptions[(string) $domainId->value] ?? '', $connectionId, $proxy);
            } catch (Throwable $exception) {
                pm_View_Status::addError($this->userMessage($exception));
                $this->json(['redirect' => $previewUrl]);

                return;
            }

            pm_View_Status::addInfo(self::lmsg('importStarted'));
            $this->json(['redirect' => pm_Context::getBaseUrl()]);

            return;
        }

        if (!$selected) {
            return;
        }

        try {
            $plan = PleskServices::importZone()->plan(
                $actor,
                DomainId::fromInt((int) $domainParam),
                ConnectionId::fromString($connectionParam),
                $this->_getParam('proxy') === '1',
            );
            $this->view->assign('plan', $plan);
            $this->view->assign('list', $this->importPlanList($plan));
            $this->view->assign('pageTitle', self::lmsg('importPreviewTitle', ['domain' => $domainOptions[$domainParam]]));
        } catch (Throwable $exception) {
            pm_View_Status::addError($this->userMessage($exception));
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
            throw new pm_Exception(self::lmsg('domainNotFound'));
        }

        $hosted = $domain->hostingProviderClientId->equals($actor->clientId);
        $ownsBinding = $binding !== null && $binding->managedByClientId->equals($actor->clientId);

        // The page is for the domain's hosting provider, and for an account
        // that still has a binding on a domain it no longer hosts.
        if (!$hosted && !$ownsBinding) {
            throw new pm_Exception(self::lmsg('domainNotFound'));
        }

        $this->subPage($domain->name->value);

        // A binding of the previous hosting provider is not this account's to
        // see. It is replaced when this account binds the domain.
        $replacesPreviousBinding = $binding !== null && !$ownsBinding;

        if ($replacesPreviousBinding) {
            $binding = null;
        }

        $syncForm = $this->syncForm($domainId);

        $unbindForm = new pm_Form_Simple();
        $unbindForm->setAttrib('id', 'dns-providers-unbind-form');
        $unbindForm->setAction($this->actionUrl('unbind'));
        $unbindForm->addElement('hidden', 'domain_id', ['value' => (string) $domainId->value]);
        $unbindForm->addElement('checkbox', 'delete_provider_zone', [
            'label' => self::lmsg('fieldDeleteZone'),
        ]);
        $unbindForm->addControlButtons([
            'sendTitle' => self::lmsg('unbindButton'),
            'cancelHidden' => true,
        ]);

        $proxyForm = new pm_Form_Simple();
        $proxyForm->setAttrib('id', 'dns-providers-proxy-form');
        $proxyForm->setAction($this->actionUrl('proxy'));
        $proxyForm->addElement('hidden', 'domain_id', ['value' => (string) $domainId->value]);
        $proxyHosts = $binding !== null && $hosted
            ? PleskServices::configureBinding()->proxyHosts($actor, $domainId)
            : [];

        $proxyForm->addElement('note', 'proxy_hosts', [
            'value' => $this->proxyTable($proxyHosts, $binding?->proxyWebRecords === true),
            'decorators' => ['ViewHelper'],
        ]);
        $proxyForm->addControlButtons([
            'sendTitle' => self::lmsg('proxyButton'),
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

        $creationFailure = $binding === null
            ? ($this->creationFailures($actor)[$domain->name->value] ?? null)
            : null;

        $this->view->assign('domain', $domain);
        $this->view->assign('binding', $binding);
        $this->view->assign('bindingStatus', $binding === null ? '' : $this->statusLabel($hosted ? $binding->status : BindingStatus::Orphaned));
        $this->view->assign('lastError', $binding === null ? '' : $this->storedMessage($binding->lastError));
        $this->view->assign('hosted', $hosted);
        $this->view->assign('replacesPreviousBinding', $replacesPreviousBinding);
        $this->view->assign('creationFailure', $creationFailure);
        $this->view->assign('creationFailureError', $creationFailure === null ? '' : $this->storedMessage($creationFailure->error));
        $this->view->assign('connection', $connection);
        $this->view->assign('providerZone', $providerZone);
        $this->view->assign('runList', $binding !== null && $hosted ? $this->syncRunList($domainId) : null);
        $this->view->assign('syncForm', $syncForm);
        $this->view->assign('unbindForm', $unbindForm);
        $this->view->assign('proxyForm', $proxyForm);
    }

    public function domainDataAction(): void
    {
        $actor = $this->actor();
        $domainId = $this->domainIdFromRequest();
        $binding = PleskServices::bindings()->findByDomainId($domainId);

        // The history belongs to the account that manages the binding.
        if ($binding === null || !$binding->managedByClientId->equals($actor->clientId)) {
            throw new pm_Exception(self::lmsg('domainNotFound'));
        }

        $this->json($this->syncRunList($domainId)->fetchData());
    }

    /**
     * What the next synchronization would do, computed now.
     */
    public function compareAction(): void
    {
        $domainId = $this->domainIdFromRequest();
        $binding = PleskServices::bindings()->findByDomainId($domainId);

        // Only the account that manages the binding learns that the domain
        // exists, as on the domain page; everyone else gets the same answer
        // for every ID.
        if ($binding === null || !$binding->managedByClientId->equals($this->actor()->clientId)) {
            throw new pm_Exception(self::lmsg('domainNotFound'));
        }

        $domain = PleskServices::domains()->find($domainId);

        if ($domain === null) {
            throw new pm_Exception(self::lmsg('domainNotFound'));
        }

        $this->subPage(self::lmsg('compareTitle', ['domain' => $domain->name->value]), 'domain?id=' . $domainId->value);
        $this->view->assign('plan', null);
        $this->view->assign('list', null);
        $this->view->assign('syncForm', $this->syncForm($domainId));

        try {
            $plan = PleskServices::syncBinding()->compareAsActor($this->actor(), $domainId);
            $this->view->assign('plan', $plan);
            $this->view->assign('list', $this->comparisonList($plan));
        } catch (Throwable $exception) {
            pm_View_Status::addError($this->userMessage($exception));
        }
    }

    public function syncAction(): void
    {
        $this->assertPost();

        $form = new pm_Form_Simple();
        $form->addElement('hidden', 'domain_id', ['required' => true]);

        if (!$form->isValid($this->post())) {
            throw new pm_Exception(self::lmsg('invalidRequest'));
        }

        $domainId = DomainId::fromInt($this->formInt($form, 'domain_id'));

        try {
            $binding = PleskServices::syncBinding()->syncAsActor($this->actor(), $domainId);

            if ($binding->status === BindingStatus::Error) {
                pm_View_Status::addError($this->storedMessageOr($binding->lastError, 'syncFailed'));
            } else {
                pm_View_Status::addInfo(self::lmsg('syncDone'));
            }
        } catch (Throwable $exception) {
            pm_View_Status::addError($this->userMessage($exception));
        }

        $this->json(['redirect' => $this->domainUrl($domainId)]);
    }

    public function proxyAction(): void
    {
        $this->assertPost();

        $form = new pm_Form_Simple();
        $form->addElement('hidden', 'domain_id', ['required' => true]);

        if (!$form->isValid($this->post())) {
            throw new pm_Exception(self::lmsg('invalidRequest'));
        }

        $domainId = DomainId::fromInt($this->formInt($form, 'domain_id'));

        try {
            $configure = PleskServices::configureBinding();
            $choices = [];

            foreach ($configure->proxyHosts($this->actor(), $domainId) as $host) {
                $posted = $this->postValue($this->hostField($host));

                // A host that was not on the submitted page keeps its state.
                if ($posted !== null) {
                    $choices[$host->name->value] = $posted === '1';
                }
            }

            $configure->setProxy(
                $this->actor(),
                $domainId,
                $this->postValue('proxy_web_records') === '1',
                $choices,
            );
            $binding = PleskServices::syncBinding()->syncAsActor($this->actor(), $domainId);

            if ($binding->status === BindingStatus::Error) {
                pm_View_Status::addError($this->storedMessageOr($binding->lastError, 'proxySavedSyncFailed'));
            } else {
                pm_View_Status::addInfo(self::lmsg('proxySaved'));
            }
        } catch (Throwable $exception) {
            pm_View_Status::addError($this->userMessage($exception));
        }

        $this->json(['redirect' => $this->domainUrl($domainId)]);
    }

    public function unbindAction(): void
    {
        $this->assertPost();

        $form = new pm_Form_Simple();
        $form->addElement('hidden', 'domain_id', ['required' => true]);
        $form->addElement('checkbox', 'delete_provider_zone');

        if (!$form->isValid($this->post())) {
            throw new pm_Exception(self::lmsg('invalidRequest'));
        }

        $domainId = DomainId::fromInt($this->formInt($form, 'domain_id'));
        $deleteZone = $this->formChecked($form, 'delete_provider_zone');

        try {
            PleskServices::unbindDomain()->unbind($this->actor(), $domainId, $deleteZone);
            pm_View_Status::addInfo(self::lmsg($deleteZone ? 'unboundZoneDeleted' : 'unboundZoneKept'));
        } catch (Throwable $exception) {
            pm_View_Status::addError($this->userMessage($exception));
            $this->json(['redirect' => $this->domainUrl($domainId)]);

            return;
        }

        $this->json(['redirect' => pm_Context::getBaseUrl()]);
    }

    public function removeConnectionAction(): void
    {
        $this->subPage(self::lmsg('removeConnectionTitle'), 'connections');

        $actor = $this->actor();
        $idParam = $this->isPost() ? $this->postValue('connection_id') : $this->_getParam('id');

        if (!is_string($idParam) || preg_match('/^[a-f0-9]{32}$/', $idParam) !== 1) {
            throw new pm_Exception(self::lmsg('connectionNotFound'));
        }

        $connectionId = ConnectionId::fromString($idParam);
        $connection = PleskServices::connections()->listOwnedBy($actor->clientId)->find($connectionId);

        if ($connection === null) {
            throw new pm_Exception(self::lmsg('connectionNotFound'));
        }

        $blocking = PleskServices::removeConnection()->blockingBindings($actor, $connectionId);
        $form = null;

        if ($blocking === 0) {
            $form = new pm_Form_Simple();
            $form->addElement('hidden', 'connection_id', ['value' => $connectionId->value, 'required' => true]);
            $form->addControlButtons([
                'sendTitle' => self::lmsg('removeConnectionButton'),
                'cancelLink' => $this->actionUrl('connections'),
            ]);

            if ($this->isPost() && $form->isValid($this->post())) {
                try {
                    PleskServices::removeConnection()->remove($actor, $connectionId);
                    pm_View_Status::addInfo(self::lmsg('connectionRemoved', ['label' => $connection->label]));
                } catch (Throwable $exception) {
                    pm_View_Status::addError($this->userMessage($exception));
                }

                $this->json(['redirect' => $this->actionUrl('connections')]);

                return;
            }
        }

        $this->view->assign('connection', $connection);
        $this->view->assign('blocking', $blocking);
        $this->view->assign('form', $form);
    }

    /**
     * Domains hosted by this account, followed by bindings this account still
     * has on domains it no longer hosts.
     */
    private function domainList(): pm_View_List_Simple
    {
        $actor = $this->actor();
        $connections = PleskServices::connections()->listOwnedBy($actor->clientId);
        $bindings = PleskServices::bindings()->listByManagedBy($actor->clientId);
        $domains = PleskServices::domains()->listHostedBy($actor->clientId);
        $failures = $this->creationFailures($actor);
        $imports = $this->importTasks($actor);
        $rows = [];

        foreach ($domains as $domain) {
            $binding = $bindings->findByDomainId($domain->id);
            $import = $binding === null ? ($imports[$domain->id->value] ?? null) : null;
            $failure = $binding === null ? ($failures[$domain->name->value] ?? null) : null;
            [$status, $error] = match (true) {
                $binding !== null => [$this->statusLabel($binding->status), $this->storedMessage($binding->lastError)],
                $import !== null && $import['running'] => [self::lmsg('importRunning', ['progress' => $import['progress']]), ''],
                $import !== null => [self::lmsg('importFailed'), $import['message']],
                $failure !== null => [self::lmsg('setupFailed'), $this->storedMessage($failure->error)],
                default => ['', ''],
            };

            $rows[] = [
                'domain' => $domain->name->value,
                'actions' => $this->domainLink($domain->id),
                'dns' => self::lmsg($domain->dnsEnabled ? 'enabled' : 'disabled'),
                'connection' => $binding === null
                    ? self::lmsg('notBound')
                    : $this->connectionLabel($binding, $connections->find($binding->connectionId)?->label),
                'status' => $status,
                'error' => $error,
            ];
        }

        foreach ($bindings as $binding) {
            if ($domains->find($binding->domainId) !== null) {
                continue;
            }

            $rows[] = [
                'domain' => $binding->zoneName->value,
                'actions' => $this->domainLink($binding->domainId),
                'dns' => '',
                'connection' => $this->connectionLabel($binding, $connections->find($binding->connectionId)?->label),
                'status' => self::lmsg('noLongerHosted'),
                'error' => '',
            ];
        }

        $list = $this->newList($rows, [
            // Plain text, so that sorting and searching work on the name.
            'domain' => ['title' => self::lmsg('columnDomain'), 'searchable' => true],
            'dns' => ['title' => self::lmsg('columnPleskDns')],
            'connection' => ['title' => self::lmsg('columnConnection')],
            'status' => ['title' => self::lmsg('columnSyncStatus')],
            'error' => ['title' => self::lmsg('columnLastError'), 'sortable' => false],
            'actions' => ['title' => self::lmsg('columnActions'), 'noEscape' => true, 'sortable' => false],
        ], 'index-data', 'domain');
        $list->setTools([
            [
                'title' => self::lmsg('toolBind'),
                'description' => self::lmsg('toolBindHint'),
                'class' => 'sb-add-new',
                'link' => $this->actionUrl('bind'),
            ],
            [
                'title' => self::lmsg('toolImport'),
                'description' => self::lmsg('toolImportHint'),
                'class' => 'sb-import',
                'link' => $this->actionUrl('import'),
            ],
        ]);

        return $list;
    }

    private function connectionList(): pm_View_List_Simple
    {
        $rows = [];

        foreach (PleskServices::connections()->listOwnedBy($this->actor()->clientId) as $connection) {
            $rows[] = [
                'label' => $connection->label,
                'provider' => $connection->providerId->value,
                'account' => $connection->externalAccountId->value ?? '',
                'status' => $connection->status->value,
                'actions' => sprintf(
                    '<a href="%s">%s</a>',
                    $this->escape($this->actionUrl('remove-connection') . '?id=' . $connection->id->value),
                    $this->escape(self::lmsg('remove')),
                ),
            ];
        }

        $list = $this->newList($rows, [
            'label' => ['title' => self::lmsg('columnLabel'), 'searchable' => true],
            'provider' => ['title' => self::lmsg('columnProvider')],
            'account' => ['title' => self::lmsg('columnAccount')],
            'status' => ['title' => self::lmsg('columnStatus')],
            'actions' => ['title' => self::lmsg('columnActions'), 'noEscape' => true, 'sortable' => false],
        ], 'connections-data', 'label');
        $list->setTools([
            [
                'title' => self::lmsg('toolAddConnection'),
                'description' => self::lmsg('toolAddConnectionHint'),
                'class' => 'sb-add-new',
                'link' => $this->actionUrl('connection'),
            ],
        ]);

        return $list;
    }

    private function syncRunList(DomainId $domainId): pm_View_List_Simple
    {
        $rows = [];

        foreach (PleskServices::syncRuns()->listByDomain($domainId) as $run) {
            $rows[] = [
                'started' => $run->startedAt->format(self::DATE_FORMAT),
                'trigger' => $run->trigger,
                'status' => $run->status,
                'created' => (string) $run->created,
                'updated' => (string) $run->updated,
                'deleted' => (string) $run->deleted,
                'unchanged' => (string) $run->unchanged,
                'failures' => (string) $run->failures,
                'error' => $this->storedMessage($run->error),
            ];
        }

        $columns = [];

        foreach (['started', 'trigger', 'status', 'created', 'updated', 'deleted', 'unchanged', 'failures', 'error'] as $column) {
            // The rows come newest first; that order is the useful one.
            $columns[$column] = ['title' => self::lmsg('run' . ucfirst($column)), 'sortable' => false];
        }

        return $this->newList($rows, $columns, 'domain-data?id=' . $domainId->value, null);
    }

    /**
     * Everything an import does, as one table.
     */
    private function importPlanList(ZoneImportPlan $plan): pm_View_List_Simple
    {
        $describe = static fn (Record $record): string => $record->type()->value . ' ' . $record->name->value;
        $ttl = fn (Record $record): string => $record->ttl->isAuto()
            ? self::lmsg('ttlAuto')
            : (string) $record->ttl->secondsOr(0);
        $row = fn (string $change, Record $record, string $note): array => [
            'change' => self::lmsg($change),
            'record' => $describe($record),
            'value' => $this->recordValue($record),
            'ttl' => $ttl($record),
            'note' => $note,
        ];
        $rows = [];

        foreach ($plan->toAdd as $record) {
            $rows[] = $row('importChangeAdd', $record, '');
        }

        foreach ($plan->toRemove as $record) {
            $rows[] = $row('importChangeRemove', $record, self::lmsg('importNoteRemove'));
        }

        foreach ($plan->providerChanges as $record) {
            $rows[] = $row('importChangeProvider', $record, self::lmsg('importNoteProvider'));
        }

        foreach ($plan->unsupported as $unsupported) {
            $rows[] = [
                'change' => self::lmsg('importChangeSkipped'),
                'record' => $unsupported->recordType . ' ' . $unsupported->name->value,
                'value' => '',
                'ttl' => '',
                'note' => self::lmsg('importNoteSkipped'),
            ];
        }

        // The preview is computed from a provider call; it is not reloaded.
        return $this->newList($rows, [
            'change' => ['title' => self::lmsg('importColumnChange'), 'sortable' => false],
            'record' => ['title' => self::lmsg('importColumnRecord'), 'sortable' => false],
            'value' => ['title' => self::lmsg('importColumnValue'), 'sortable' => false],
            'ttl' => ['title' => self::lmsg('importColumnTtl'), 'sortable' => false],
            'note' => ['title' => self::lmsg('importColumnNote'), 'sortable' => false],
        ], null, null);
    }

    /**
     * Everything a synchronization would do, as one table; null when it
     * would do nothing and keeps nothing.
     */
    private function comparisonList(RecordPlan $plan): ?pm_View_List_Simple
    {
        $describe = static fn (Record $record): string => $record->type()->value . ' ' . $record->name->value;
        $row = fn (string $change, string $record, ?Record $panel, ?Record $provider, string $note): array => [
            'change' => self::lmsg($change),
            'record' => $record,
            'panel' => $panel === null ? '' : $this->recordSummary($panel),
            'provider' => $provider === null ? '' : $this->recordSummary($provider),
            'note' => $note,
        ];
        $rows = [];

        foreach ($plan->creates as $record) {
            $rows[] = $row('compareCreate', $describe($record), $record, null, '');
        }

        foreach ($plan->updates as $update) {
            $rows[] = $row(
                'compareUpdate',
                $describe($update->desired),
                $update->desired,
                $update->current,
                self::lmsg($update->formatOnly ? 'compareNoteQuotes' : 'compareNoteUpdate'),
            );
        }

        foreach ($plan->deletions as $record) {
            $rows[] = $row('compareDelete', $describe($record), null, $record, self::lmsg('compareNoteDelete'));
        }

        foreach ($plan->failures as $failure) {
            $rows[] = $row('compareNotSynchronized', $describe($failure->record), $failure->record, null, $failure->reason);
        }

        foreach ($plan->unreadable as $unreadable) {
            $rows[] = [
                'change' => self::lmsg('compareNotSynchronized'),
                'record' => $unreadable->recordType . ' ' . $unreadable->name->value,
                'panel' => '',
                'provider' => '',
                'note' => $unreadable->reason,
            ];
        }

        foreach ($plan->kept as $kept) {
            $rows[] = $row('compareKept', $describe($kept->record), null, $kept->record, self::lmsg(match ($kept->reason) {
                KeptReason::ProviderNameserver => 'compareNoteProviderNameserver',
                KeptReason::NameserverAddress => 'compareNoteNameserverAddress',
                KeptReason::PanelRecordNotSynchronized => 'compareNotePanelRecord',
            }));
        }

        foreach ($plan->unsupported as $unsupported) {
            $rows[] = [
                'change' => self::lmsg('compareKept'),
                'record' => $unsupported->recordType . ' ' . $unsupported->name->value,
                'panel' => '',
                'provider' => '',
                'note' => self::lmsg('compareNoteUnsupported', ['reason' => $unsupported->reason]),
            ];
        }

        if ($rows === []) {
            return null;
        }

        // The comparison is computed from a provider call; it is not reloaded.
        return $this->newList($rows, [
            'change' => ['title' => self::lmsg('importColumnChange'), 'sortable' => false],
            'record' => ['title' => self::lmsg('importColumnRecord'), 'sortable' => false],
            'panel' => ['title' => self::lmsg('compareColumnPanel'), 'sortable' => false],
            'provider' => ['title' => self::lmsg('compareColumnProvider'), 'sortable' => false],
            'note' => ['title' => self::lmsg('importColumnNote'), 'sortable' => false],
        ], null, null);
    }

    /**
     * The value, TTL, and proxy state of a record for a table cell.
     */
    private function recordSummary(Record $record): string
    {
        $parts = [
            $this->recordValue($record),
            'TTL ' . ($record->ttl->isAuto() ? self::lmsg('ttlAuto') : (string) $record->ttl->secondsOr(0)),
        ];

        if ($record->type()->isProxyable() && $record->options->boolOr('proxied', false)) {
            $parts[] = self::lmsg('proxyProxied');
        }

        return implode(' · ', $parts);
    }

    /**
     * The value of a record as Plesk shows it, shortened for a table cell.
     */
    private function recordValue(Record $record): string
    {
        $value = match (true) {
            $record instanceof ARecord, $record instanceof AaaaRecord => $record->address->value,
            $record instanceof CnameRecord => $record->target->value,
            $record instanceof NsRecord => $record->nameserver->value,
            $record instanceof PtrRecord => $record->target->value,
            $record instanceof MxRecord => $record->priority . ' ' . $record->exchange->value,
            $record instanceof TxtRecord => $record->text,
            $record instanceof SrvRecord => sprintf(
                '%d %d %d %s',
                $record->priority,
                $record->weight,
                $record->port,
                $record->target->value,
            ),
            $record instanceof CaaRecord => sprintf('%d %s %s', $record->flags, $record->tag->value, $record->value),
            $record instanceof DsRecord => sprintf(
                '%d %d %d %s',
                $record->keyTag,
                $record->algorithm,
                $record->digestType,
                $record->digest,
            ),
            $record instanceof TlsaRecord => sprintf(
                '%d %d %d %s',
                $record->usage,
                $record->selector,
                $record->matchingType,
                $record->certificate,
            ),
            $record instanceof HttpsRecord => trim(sprintf(
                '%d %s %s',
                $record->priority,
                $record->target->value,
                $record->parameters,
            )),
            default => '',
        };

        return mb_strlen($value, 'UTF-8') > 80 ? mb_substr($value, 0, 79, 'UTF-8') . '…' : $value;
    }

    /**
     * @param list<array<string, string>> $rows
     * @param array<string, array<string, bool|string>> $columns
     */
    private function newList(array $rows, array $columns, ?string $dataAction, ?string $sortField): pm_View_List_Simple
    {
        // A list without paging prints "NaN items total".
        $options = ['pageable' => true, 'defaultItemsPerPage' => 100];

        if ($sortField !== null) {
            $options['defaultSortField'] = $sortField;
            $options['defaultSortDirection'] = pm_View_List_Simple::SORT_DIR_UP;
        }

        $view = $this->view;

        if (!$view instanceof Zend_View) {
            throw new pm_Exception(self::lmsg('invalidRequest'));
        }

        $list = new pm_View_List_Simple($view, $this->request(), $options);
        $list->setColumns($columns);
        $list->setData($rows);

        if ($dataAction !== null) {
            $list->setDataUrl(['link' => $this->actionUrl($dataAction)]);
        }

        return $list;
    }

    /**
     * Domains that can be bound or imported, and this account's connections.
     *
     * @return array{array<int, string>, array<string, string>}
     */
    private function bindOptions(Actor $actor): array
    {
        $bindings = PleskServices::bindings()->listByManagedBy($actor->clientId);
        $domainOptions = [];

        foreach (PleskServices::domains()->listHostedBy($actor->clientId) as $domain) {
            if ($domain->dnsEnabled && $bindings->findByDomainId($domain->id) === null) {
                $domainOptions[$domain->id->value] = $domain->name->value;
            }
        }

        $connectionOptions = [];

        foreach (PleskServices::connections()->listOwnedBy($actor->clientId) as $connection) {
            $connectionOptions[$connection->id->value] = $connection->label;
        }

        return [$domainOptions, $connectionOptions];
    }

    /**
     * The domain a link from a domain page asks for, when it can be chosen.
     *
     * @param array<int, string> $domainOptions
     */
    private function preselectedDomain(array $domainOptions): ?string
    {
        $requested = $this->_getParam('domain_id');

        if (is_string($requested) && preg_match('/^\d+$/', $requested) === 1 && array_key_exists((int) $requested, $domainOptions)) {
            return $requested;
        }

        return null;
    }

    private function syncForm(DomainId $domainId): pm_Form_Simple
    {
        $form = new pm_Form_Simple();
        $form->setAttrib('id', 'dns-providers-sync-form');
        $form->setAction($this->actionUrl('sync'));
        $form->addElement('hidden', 'domain_id', ['value' => (string) $domainId->value]);
        $form->addControlButtons([
            'sendTitle' => self::lmsg('syncButton'),
            'cancelHidden' => true,
        ]);

        return $form;
    }

    /**
     * A page below one of the two tabs: its own title and a way back.
     */
    private function subPage(string $title, string $parentAction = ''): void
    {
        $this->view->assign('pageTitle', $title);
        $this->view->assign('backTools', [[
            'title' => self::lmsg('back'),
            'description' => self::lmsg('backHint'),
            'class' => 'sb-back',
            'link' => $parentAction === '' ? pm_Context::getBaseUrl() : $this->actionUrl($parentAction),
        ]]);
    }

    private function hostField(ProxyHost $host): string
    {
        // Form field names must be alphanumeric.
        return 'host' . md5($host->name->value);
    }

    /**
     * The proxy choices as Plesk's list table, with one switch per host.
     *
     * @param list<ProxyHost> $hosts
     */
    private function proxyTable(array $hosts, bool $defaultProxied): string
    {
        $rows = [];

        foreach ($hosts as $host) {
            $types = [];
            $contents = [];

            foreach ($host->records as $record) {
                $types[$record->type()->value] = true;
                $contents[] = match (true) {
                    $record instanceof ARecord, $record instanceof AaaaRecord => $record->address->value,
                    $record instanceof CnameRecord => $record->target->value,
                    default => $record->type()->value,
                };
            }

            $name = $this->escape($host->name->value);

            if ($host->protected) {
                $name .= '<div class="pul-text pul-text--muted">' . $this->escape(self::lmsg('proxyUsedByService')) . '</div>';
            }

            $field = $this->hostField($host);
            $rows[] = '<tr class="odd">'
                . '<td>' . $this->escape(implode(', ', array_keys($types))) . '</td>'
                . '<td>' . $name . '</td>'
                . '<td>' . $this->escape(implode(', ', $contents)) . '</td>'
                . '<td>' . $this->switchControl($field, 'proxy-' . $field, $host->proxied, self::lmsg('proxyProxied')) . '</td>'
                . '</tr>';
        }

        if ($rows === []) {
            $rows[] = '<tr class="odd"><td colspan="4" class="pul-text pul-text--muted">'
                . $this->escape(self::lmsg('proxyNoHosts'))
                . '</td></tr>';
        }

        $rows[] = '<tr class="odd">'
            . '<td></td>'
            . '<td>' . $this->escape(self::lmsg('proxyDefaultName')) . '</td>'
            . '<td class="pul-text pul-text--muted">' . $this->escape(self::lmsg('fieldProxyDefaultHint')) . '</td>'
            . '<td>' . $this->switchControl('proxy_web_records', 'proxy-web-records', $defaultProxied, self::lmsg('proxyProxied')) . '</td>'
            . '</tr>';

        return '<div class="list"><table width="100%" cellspacing="0"><thead><tr>'
            . '<th>' . $this->escape(self::lmsg('proxyColumnType')) . '</th>'
            . '<th>' . $this->escape(self::lmsg('proxyColumnName')) . '</th>'
            . '<th>' . $this->escape(self::lmsg('proxyColumnContent')) . '</th>'
            . '<th>' . $this->escape(self::lmsg('proxyColumnStatus')) . '</th>'
            . '</tr></thead><tbody>' . implode('', $rows) . '</tbody></table></div>';
    }

    private function switchControl(string $name, string $id, bool $checked, string $label): string
    {
        return sprintf(
            '<input type="hidden" name="%s" value="0">'
            . '<label class="pul-switch">'
            . '<span class="pul-switch__label">%s</span>'
            . '<input type="checkbox" name="%s" id="%s" value="1"%s>'
            . '<span class="pul-switch__indicator"></span>'
            . '</label>',
            $this->escape($name),
            $this->escape($label),
            $this->escape($name),
            $this->escape($id),
            $checked ? ' checked' : '',
        );
    }

    private function statusLabel(BindingStatus $status): string
    {
        return self::lmsg('status_' . $status->value);
    }

    /**
     * Why DNS changes are not reaching this extension, or null when they are.
     */
    private function backendWarning(): ?string
    {
        try {
            $backend = PleskServices::dnsBackend();

            if (!$backend->isCustomActive()) {
                return 'backendWarningNotEnabled';
            }

            if (!$backend->isOwnedBy(Extension::ID)) {
                return 'backendWarningOther';
            }
        } catch (Throwable) {
            // The domain list must not depend on the server's DNS settings.
        }

        return null;
    }

    private function connectionLabel(DomainBinding $binding, ?string $label): string
    {
        return $label ?? $binding->connectionId->value;
    }

    private function domainLink(DomainId $domainId): string
    {
        return sprintf('<a href="%s">%s</a>', $this->escape($this->domainUrl($domainId)), $this->escape(self::lmsg('manage')));
    }

    private function domainUrl(DomainId $domainId): string
    {
        return $this->actionUrl('domain') . '?id=' . $domainId->value;
    }

    private function actionUrl(string $action): string
    {
        return pm_Context::getBaseUrl() . 'index.php/index/' . $action;
    }

    /**
     * A failure from the application layer in the panel's language. Provider
     * and Plesk errors are already text and are shown as they are.
     */
    private function userMessage(Throwable $exception): string
    {
        if ($exception instanceof UserError) {
            return self::lmsg($exception->messageKey, $exception->parameters);
        }

        return $this->storedMessage($exception->getMessage());
    }

    /**
     * Text that was stored by an earlier request: a message key is translated,
     * anything else is final.
     */
    private function storedMessage(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $key = UserError::storedKey($text);

        return $key === null ? $text : self::lmsg($key);
    }

    /**
     * A stored message, or the given message when nothing was stored.
     */
    private function storedMessageOr(?string $text, string $emptyKey): string
    {
        $message = $this->storedMessage($text);

        return $message === '' ? self::lmsg($emptyKey) : $message;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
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
                throw new pm_Exception(self::lmsg('importAlreadyRunning'));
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
            throw new pm_Exception(self::lmsg('permissionDenied'));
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

    /**
     * `id` in the extension's own links. Plesk's domain pages pass the site
     * as `site_id` and its subscription as `dom_id`.
     */
    private function domainIdFromRequest(): DomainId
    {
        $id = $this->_getParam('id') ?? $this->_getParam('site_id') ?? $this->_getParam('dom_id');

        if (!is_int($id) && !(is_string($id) && preg_match('/^\d+$/', $id) === 1)) {
            throw new pm_Exception(self::lmsg('domainNotFound'));
        }

        return DomainId::fromInt((int) $id);
    }

    private function request(): \Zend_Controller_Request_Http
    {
        $request = $this->getRequest();

        if (!$request instanceof \Zend_Controller_Request_Http) {
            throw new pm_Exception(self::lmsg('invalidRequest'));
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
            throw new pm_Exception(self::lmsg('invalidRequest'));
        }
    }

    private function formString(pm_Form_Simple $form, string $name): string
    {
        $value = $form->getValue($name);

        if (!is_string($value)) {
            throw new pm_Exception(self::lmsg('invalidFormValue'));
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
            throw new pm_Exception(self::lmsg('invalidFormValue'));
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

        throw new pm_Exception(self::lmsg('invalidFormValue'));
    }

    private function formChecked(pm_Form_Simple $form, string $name): bool
    {
        $value = $form->getValue($name);

        return $value === '1' || $value === 1 || $value === true;
    }

    /**
     * Shows a failure on the form that was submitted. The panel submits
     * forms in the background, so a message added with pm_View_Status would
     * appear only on the next page.
     */
    private function formError(string $message, ?string $linkUrl = null, string $linkText = ''): void
    {
        $content = $this->escape($message);

        if ($linkUrl !== null) {
            $content .= ' <a href="' . $this->escape($linkUrl) . '">' . $this->escape($linkText) . '</a>';
        }

        $this->json([
            'status' => 'error',
            'statusMessages' => [['status' => 'error', 'content' => $content]],
        ]);
    }

    /**
     * The import page with the plan for a domain and a connection.
     */
    private function importPreviewUrl(DomainId $domainId, ConnectionId $connectionId, bool $proxy): string
    {
        return $this->actionUrl('import') . '?' . http_build_query([
            'domain_id' => $domainId->value,
            'connection_id' => $connectionId->value,
            'proxy' => $proxy ? '1' : '0',
        ]);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function json(array $payload): void
    {
        /** @phpstan-ignore-next-line Plesk's helper broker stub does not expose json(). */
        $this->_helper->json($payload);
    }
}
