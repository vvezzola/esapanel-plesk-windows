<?php

/**
 * The pages of the extension, for the administrator of Plesk only: the Esapanel connected, the modules used with
 * their plans, the customers waiting for a choice and the access of the customers to the Esapanel.
 */
class IndexController extends pm_Controller_Action
{
    /** @var Modules_Esapanel_Store */
    private $store;

    /** @var Modules_Esapanel_Connections */
    private $connections;

    public function init(): void
    {
        parent::init();

        if (! pm_Session::getClient()->isAdmin()) {
            throw new pm_Exception($this->lmsg('permissionDenied'));
        }

        $this->store = new Modules_Esapanel_Store();
        $this->connections = new Modules_Esapanel_Connections($this->store);
        $this->view->pageTitle = 'Esapanel';
    }

    /**
     * The connections, with the last synchronization of each, and the settings.
     */
    public function indexAction(): void
    {
        $rows = [];

        foreach ($this->connections->all() as $id => $connection) {
            $rows[] = [
                'connection' => $connection,
                'report' => $this->store->get('report.' . $id),
                'modules' => $this->modules($connection),
                'pending' => count((new Modules_Esapanel_Sync($this->store, $this->connections))->pending($id)),
            ];
        }

        $settings = (array) $this->store->get('settings', []);
        $form = new pm_Form_Simple();
        $form->addElement('checkbox', 'customer_access', [
            'label' => $this->lmsg('customerAccess'),
            'description' => $this->lmsg('customerAccessHint'),
            'value' => ! empty($settings['customer_access']),
        ]);
        $form->addControlButtons(['hideLegend' => true, 'cancelHidden' => true, 'sendTitle' => $this->lmsg('save')]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            $this->store->set('settings', ['customer_access' => (bool) $form->getValue('customer_access')] + $settings);
            $this->_status->addMessage('info', $this->lmsg('saved'));
            $this->leave('index');
        }

        $this->view->rows = $rows;
        $this->view->offersNsp = array_filter($rows, function (array $row) {
            return in_array('nsp', $row['connection']['modules'], true);
        }) !== [];
        $this->view->settingsForm = $form;
        $this->view->version = pm_Context::getModuleInfo()->version;
        $this->view->update = (new Modules_Esapanel_Updates($this->store))->available($this->view->version);
    }

    /**
     * Update the extension to the newest version published, with a button: Plesk downloads it and installs it, keeping
     * the connections and the settings.
     */
    public function updateAction(): void
    {
        $updates = new Modules_Esapanel_Updates($this->store);
        $installed = pm_Context::getModuleInfo()->version;
        $release = null;

        try {
            $release = $updates->available($installed, true);
        } catch (Modules_Esapanel_Exception $exception) {
            $this->_status->addMessage('error', $exception->getMessage());
        }

        $form = new pm_Form_Simple();

        if ($release !== null) {
            $form->addControlButtons(['hideLegend' => true, 'sendTitle' => $this->lmsg('updateTo', ['version' => $release['version']]), 'cancelLink' => pm_Context::getBaseUrl()]);
        }

        if ($release !== null && $this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            try {
                $updates->install($release);
            } catch (Modules_Esapanel_Exception $exception) {
                $this->refuse($exception->getMessage());

                return;
            }

            $this->_status->addMessage('info', $this->lmsg('updated', ['version' => $release['version']]));
            $this->leave('index');
        }

        $this->view->pageTitle = $this->lmsg('updateTitle');
        $this->view->installed = $installed;
        $this->view->release = $release;
        $this->view->form = $form;
    }

    /**
     * Connect an Esapanel with the key of an API account of the reseller of this server.
     */
    public function connectAction(): void
    {
        $form = new pm_Form_Simple();
        $form->addElement('text', 'url', ['label' => $this->lmsg('esapanelAddress'), 'description' => $this->lmsg('esapanelAddressHint'), 'required' => true]);
        $form->addElement('password', 'key', ['label' => $this->lmsg('apiKey'), 'description' => $this->lmsg('apiKeyHint'), 'required' => true]);
        $form->addControlButtons(['sendTitle' => $this->lmsg('connect'), 'cancelLink' => pm_Context::getBaseUrl()]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            try {
                $connection = $this->connections->connect((string) $form->getValue('url'), (string) $form->getValue('key'));
                $this->_status->addMessage('info', $this->lmsg('connected', ['url' => $connection['url']]));
                $this->leave('modules', ['id' => $connection['id']]);
            } catch (Modules_Esapanel_Exception $exception) {
                $this->refuse($exception->getMessage());
            }
        }

        $this->view->pageTitle = $this->lmsg('connectTitle');
        $this->view->form = $form;
    }

    /**
     * The modules of an Esapanel: which ones are used from here, each with its plans.
     */
    public function modulesAction(): void
    {
        $id = (string) $this->getRequest()->getParam('id');

        try {
            $this->connections->refreshModules($id);
            $connection = $this->connections->find($id);
        } catch (Modules_Esapanel_Exception $exception) {
            $this->_status->addMessage('error', $exception->getMessage());
            $this->leave('index');

            return;
        }

        $this->view->pageTitle = $this->lmsg('modulesTitle', ['url' => $connection['url']]);
        $this->view->id = $id;
        $this->view->modules = $this->modules($connection);
    }

    /**
     * Link the service plans of Plesk, of the administrator and of the resellers, to the plans of one module of the
     * Esapanel.
     */
    public function plansAction(): void
    {
        $id = (string) $this->getRequest()->getParam('id');
        // Not named "module": Plesk keeps that name for itself in its requests.
        $module = (string) $this->getRequest()->getParam('code');
        $modules = new Modules_Esapanel_Modules($this->store);

        try {
            $connection = $this->connections->find($id);

            if (! in_array($module, Modules_Esapanel_Modules::SUPPORTED, true) || ! in_array($module, $connection['modules'], true) || $modules->mode($id, $module) !== 'on') {
                $this->leave('modules', ['id' => $id]);

                return;
            }

            $esapanelPlans = $this->connections->client($id)->call('GET', 'plans');
            $links = $modules->links($id);
            Modules_Esapanel_Runner::rememberPlans($this->store, $id, $esapanelPlans);
            $plesk = new Modules_Esapanel_Plesk();
            $pleskPlans = $plesk->plans();
            $subscriptions = $plesk->subscriptions();
            $counts = array_count_values(array_filter(array_column($subscriptions, 'plan_guid')));
            $using = $module === 'nsp' ? $this->namingSecondary($id, $plesk, $subscriptions) : null;
        } catch (Modules_Esapanel_Exception $exception) {
            $this->_status->addMessage('error', $exception->getMessage());
            $this->leave('index');

            return;
        }

        $options = ['' => $this->lmsg('notLinked')];

        foreach ($esapanelPlans as $plan) {
            if (Modules_Esapanel_Modules::offers($plan, $module)) {
                $options[(string) $plan['id']] = (string) $plan['label'];
            }
        }

        $form = new pm_Form_Simple();

        foreach ($pleskPlans as $guid => $plan) {
            $form->addElement('select', 'plan_' . md5($guid), [
                'label' => $plan['owner'] === '' ? $plan['name'] : $this->lmsg('resellerPlan', ['plan' => $plan['name'], 'reseller' => $plan['owner']]),
                'description' => $using === null
                    ? $this->lmsg('planSubscriptions', ['count' => $counts[$guid] ?? 0])
                    : $this->lmsg('planSubscriptionsNsp', ['count' => $counts[$guid] ?? 0, 'using' => $using[$guid] ?? 0]),
                'multiOptions' => $options,
                'value' => isset($links[$module][$guid]) ? (string) $links[$module][$guid] : '',
            ]);
        }

        $form->addControlButtons(['hideLegend' => true, 'sendTitle' => $this->lmsg('save'), 'cancelLink' => pm_Context::getActionUrl('index', 'modules') . '?id=' . rawurlencode($id)]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            $chosen = [];

            foreach ($pleskPlans as $guid => $plan) {
                $value = (string) $form->getValue('plan_' . md5($guid));

                if ($value !== '' && isset($options[$value])) {
                    $chosen[$guid] = (int) $value;
                }
            }

            $modules->link($id, $module, $chosen);
            $this->_status->addMessage('info', $this->lmsg('plansSaved'));
            $this->leave('modules', ['id' => $id]);
        }

        $this->view->pageTitle = $this->lmsg('plansTitle', ['module' => $this->moduleName($module)]);
        $this->view->form = $form;
        $this->view->intro = $this->lmsg($module === 'nsp' ? 'plansIntroNsp' : 'plansIntro');
        $this->view->hasPlans = $pleskPlans !== [];
        $this->view->offersPlans = count($options) > 1;
    }

    /**
     * The customers of Plesk with the email of a customer the Esapanel already has: link or create.
     */
    public function pendingAction(): void
    {
        $id = (string) $this->getRequest()->getParam('id');
        $sync = new Modules_Esapanel_Sync($this->store, $this->connections);
        $pending = $sync->pending($id);
        $form = new pm_Form_Simple();

        foreach ($pending as $pleskId => $item) {
            $form->addElement('radio', 'customer_' . (int) $pleskId, [
                'label' => $item['name'] . ' (' . $item['email'] . ')',
                'multiOptions' => [
                    'wait' => $this->lmsg('decideLater'),
                    (string) $item['candidate'] => $this->lmsg('linkTo', ['name' => $item['candidate_name']]),
                    'new' => $this->lmsg('createNew'),
                ],
                'value' => 'wait',
            ]);
        }

        $form->addControlButtons(['hideLegend' => true, 'sendTitle' => $this->lmsg('save'), 'cancelLink' => pm_Context::getBaseUrl()]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            foreach ($pending as $pleskId => $item) {
                $choice = (string) $form->getValue('customer_' . (int) $pleskId);

                if ($choice === 'new' || $choice === (string) $item['candidate']) {
                    $sync->decide($id, (int) $pleskId, $choice === 'new' ? 'new' : (int) $choice);
                }
            }

            $this->_status->addMessage('info', $this->lmsg('choicesSaved'));
            $this->leave('index');
        }

        $this->view->pageTitle = $this->lmsg('pendingTitle');
        $this->view->form = $form;
        $this->view->hasPending = $pending !== [];
    }

    /**
     * Synchronize now, instead of waiting for the next run.
     */
    public function syncAction(): void
    {
        $form = new pm_Form_Simple();
        $form->addControlButtons(['hideLegend' => true, 'sendTitle' => $this->lmsg('syncNow'), 'cancelLink' => pm_Context::getBaseUrl()]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            $results = Modules_Esapanel_Runner::runAll();
            Modules_Esapanel_Runner::runNsp(true);
            $this->_status->addMessage($results === null ? 'warning' : 'info', $this->lmsg($results === null ? 'syncBusy' : 'syncDone'));
            $this->leave('index');
        }

        $this->view->pageTitle = $this->lmsg('syncNow');
        $this->view->form = $form;
    }

    /**
     * Forget an Esapanel: what was created there stays.
     */
    public function disconnectAction(): void
    {
        $id = (string) $this->getRequest()->getParam('id');

        try {
            $connection = $this->connections->find($id);
        } catch (Modules_Esapanel_Exception $exception) {
            $this->leave('index');

            return;
        }

        if ((new Modules_Esapanel_Nsp($this->store, $this->connections))->state($id)['active']) {
            $this->_status->addMessage('warning', $this->lmsg('nspFirst'));
            $this->leave('nsp', ['id' => $id]);

            return;
        }

        $form = new pm_Form_Simple();
        $form->addControlButtons(['hideLegend' => true, 'sendTitle' => $this->lmsg('disconnect'), 'cancelLink' => pm_Context::getBaseUrl()]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            $this->connections->disconnect($id);
            $this->_status->addMessage('info', $this->lmsg('disconnected', ['url' => $connection['url']]));
            $this->leave('index');
        }

        $this->view->pageTitle = $this->lmsg('disconnectTitle', ['url' => $connection['url']]);
        $this->view->form = $form;
    }

    /**
     * The secondaries of the Esapanel connected: one row for each Esapanel that offers NSP, with the number of its zones.
     */
    public function secondariesAction(): void
    {
        $nsp = new Modules_Esapanel_Nsp($this->store, $this->connections);
        $rows = [];

        foreach ($this->connections->all() as $id => $connection) {
            if (! in_array('nsp', $connection['modules'], true)) {
                continue;
            }

            $state = $nsp->state($id);
            $rows[] = [
                'connection' => $connection,
                'active' => $state['active'],
                'name_server' => (string) ($state['secondary']['name_server'] ?? ''),
                'zones' => count($state['listed']),
                'leaving' => count($state['leaving']),
                'refused' => count(Modules_Esapanel_Nsp::refused($state)),
                'without_plan' => count($state['without_plan']),
                'unconnected' => $state['active'] ? count($state['unconnected']) : 0,
                'report' => $state['report'],
            ];
        }

        $this->view->pageTitle = $this->lmsg('nspSecondariesTitle');
        $this->view->rows = $rows;
    }

    /**
     * NSP of one Esapanel: activate it, see its zones and their state.
     */
    public function nspAction(): void
    {
        $id = (string) $this->getRequest()->getParam('id');
        $nsp = new Modules_Esapanel_Nsp($this->store, $this->connections);

        try {
            $connection = $this->connections->find($id);

            if (! $nsp->offered($id)) {
                throw new Modules_Esapanel_Exception($this->lmsg('nspNotOffered'));
            }
        } catch (Modules_Esapanel_Exception $exception) {
            $this->_status->addMessage('error', $exception->getMessage());
            $this->leave('index');

            return;
        }

        $this->view->pageTitle = $this->lmsg('nspTitle', ['url' => $connection['url']]);
        $this->view->id = $id;
        $state = $nsp->state($id);
        $this->view->state = $state;

        if (! $state['active']) {
            $form = new pm_Form_Simple();
            $form->addControlButtons(['hideLegend' => true, 'sendTitle' => $this->lmsg('activate'), 'cancelLink' => pm_Context::getActionUrl('index', 'secondaries')]);

            if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
                try {
                    Modules_Esapanel_Runner::withNspLock(function () use ($nsp, $id) {
                        $nsp->activate($id);
                    });
                    $hasPlans = ((new Modules_Esapanel_Modules($this->store))->links($id)['nsp'] ?? []) !== [];

                    if ($hasPlans) {
                        // The subscriptions first: those suspended when the module was withdrawn come back.
                        Modules_Esapanel_Runner::runAll();
                    }

                    // The first reading at once: the page shows the zones found.
                    Modules_Esapanel_Runner::runNsp(true);
                    $this->_status->addMessage('info', $this->lmsg($hasPlans ? 'nspActivated' : 'nspActivatedPlans'));
                    // Without plans no subscription has the module: they come next.
                    $hasPlans ? $this->leave('nsp', ['id' => $id]) : $this->leave('plans', ['id' => $id, 'code' => 'nsp']);
                } catch (Modules_Esapanel_Exception $exception) {
                    $this->refuse($exception->getMessage());
                }
            }

            $this->view->form = $form;

            return;
        }

        // The state of each zone on the secondary, as the Esapanel gives it.
        $zones = [];

        try {
            $client = $this->connections->client($id);
        } catch (Modules_Esapanel_Exception $exception) {
            $this->_status->addMessage('warning', $exception->getMessage());
            $client = null;
        }

        $subscriptions = [];

        foreach ($state['listed'] as $listed) {
            $subscriptions[$listed['subscription']] = $listed['label'];
        }

        foreach ($client === null ? [] : $subscriptions as $subscriptionId => $label) {
            try {
                foreach ((array) ($client->call('GET', 'subscriptions/' . $subscriptionId . '/nsp/secondary/zones')['zones'] ?? []) as $zone) {
                    $zones[(string) $zone['zone']] = $zone;
                }
            } catch (Modules_Esapanel_Exception $exception) {
                $this->_status->addMessage('warning', $label . ': ' . $exception->getMessage());
            }
        }

        $this->view->zones = $zones;
        $this->view->refused = Modules_Esapanel_Nsp::refused($state);
        $this->view->hasSubscriptions = $nsp->subscriptions($id) !== [];
    }

    /**
     * Switch NSP off: leave the zones on the secondary until their expiry, or withdraw them.
     */
    public function nspOffAction(): void
    {
        $id = (string) $this->getRequest()->getParam('id');
        $nsp = new Modules_Esapanel_Nsp($this->store, $this->connections);
        $form = new pm_Form_Simple();
        $form->addElement('radio', 'zones', [
            'label' => $this->lmsg('nspOffZones'),
            'multiOptions' => ['leave' => $this->lmsg('nspOffLeave'), 'withdraw' => $this->lmsg('nspOffWithdraw')],
            'value' => 'leave',
        ]);
        $form->addControlButtons(['hideLegend' => true, 'sendTitle' => $this->lmsg('deactivate'), 'cancelLink' => pm_Context::getActionUrl('index', 'nsp') . '?id=' . rawurlencode($id)]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            try {
                Modules_Esapanel_Runner::withNspLock(function () use ($nsp, $id, $form) {
                    $nsp->deactivate($id, $form->getValue('zones') === 'withdraw', new Modules_Esapanel_Plesk());
                });
                $this->_status->addMessage('info', $this->lmsg('nspDeactivated'));
                $this->leave('secondaries');
            } catch (Modules_Esapanel_Exception $exception) {
                $this->refuse($exception->getMessage());
            }
        }

        $this->view->pageTitle = $this->lmsg('nspOffTitle');
        $this->view->form = $form;
    }

    /**
     * Go to another page of the extension. Plesk sends its forms with AJAX and goes where the JSON answer says: an
     * ordinary redirect would be followed unseen, and the page would stay as it is.
     *
     * @param  array<string, string>  $params
     */
    private function leave(string $action, array $params = []): void
    {
        if ($this->getRequest()->isPost()) {
            $this->_helper->json(['redirect' => pm_Context::getActionUrl('index', $action) . ($params === [] ? '' : '?' . http_build_query($params))]);
        }

        $this->_helper->redirector($action, 'index', null, $params);
    }

    /**
     * Refuse a form, with the reason: the page stays with what the administrator wrote.
     */
    private function refuse(string $message): void
    {
        $this->_helper->json(['status' => 'error', 'statusMessages' => [['status' => 'error', 'content' => htmlspecialchars($message, ENT_NOQUOTES)]]]);
    }

    /**
     * The modules an Esapanel offers, those the extension can use first.
     *
     * @param  array{id: string, modules: list<string>}  $connection
     * @return list<array{code: string, name: string, supported: bool, active: bool, plans: int}>
     */
    private function modules(array $connection): array
    {
        $modules = new Modules_Esapanel_Modules($this->store);
        $links = $modules->links($connection['id']);
        $rows = [];

        foreach ($connection['modules'] as $code) {
            $supported = in_array($code, Modules_Esapanel_Modules::SUPPORTED, true);
            $rows[] = [
                'code' => $code,
                'name' => $this->moduleName($code),
                'supported' => $supported,
                'active' => $supported && $modules->mode($connection['id'], $code) === 'on',
                'plans' => count($links[$code] ?? []),
            ];
        }

        usort($rows, function (array $one, array $other) {
            return [$other['supported'], $one['name']] <=> [$one['supported'], $other['name']];
        });

        return $rows;
    }

    /**
     * How many subscriptions of each service plan of Plesk have a zone that names the secondary; null when the Esapanel
     * does not tell its name.
     *
     * @param  array<int, array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}>  $subscriptions
     * @return array<string, int>|null
     *
     * @throws Modules_Esapanel_Exception when Plesk cannot be read
     */
    private function namingSecondary(string $id, Modules_Esapanel_Plesk $plesk, array $subscriptions): ?array
    {
        try {
            $name = (new Modules_Esapanel_Nsp($this->store, $this->connections))->secondary($id)['name_server'];
        } catch (Modules_Esapanel_Exception $exception) {
            $this->_status->addMessage('warning', $exception->getMessage());

            return null;
        }

        $using = [];

        foreach ($plesk->nameServersBySubscription() as $pleskId => $named) {
            $guid = $subscriptions[$pleskId]['plan_guid'] ?? '';

            if ($guid !== '' && in_array($name, $named, true)) {
                $using[$guid] = ($using[$guid] ?? 0) + 1;
            }
        }

        return $using;
    }

    private function moduleName(string $code): string
    {
        return in_array($code, ['csp', 'cyp', 'drp', 'nsp', 'ucp', 'wfp'], true) ? $this->lmsg('module_' . $code) : strtoupper($code);
    }
}
