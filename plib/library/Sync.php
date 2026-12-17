<?php

/**
 * Plesk commands, the Esapanel follows: a subscription of Plesk with a linked service plan gets its subscription in the
 * Esapanel, with the linked plan, under the same customer, when it uses a module switched on (Modules): the link tells
 * which plan, not who gets it. NSP is used when a zone of the subscription names the secondary among its NS records. The
 * extension keeps the correspondence; in the Esapanel every object carries a reference to the Plesk object (`external_ref`), so that a lost correspondence is
 * found again instead of creating a double. The reference is enough: an Idempotency-Key would bring back for a day a
 * refusal whose cause the administrator has already removed.
 *
 * - A customer of Plesk with the email of a customer that the reseller of the server already has is not created: the
 *   administrator chooses whether to link it to that customer or to create a new one. A customer that comes from this
 *   same Plesk is never offered: two customers of Plesk would share one, and their subscriptions with it.
 * - A module no longer used (no zone names the secondary any more) suspends its subscription after a day, as a zone
 *   leaves the secondary: a DNS template applied by mistake switches nothing off. Used again, it comes back.
 * - Suspension follows Plesk both ways; a subscription removed from Plesk, or moved to a plan that is not linked, is
 *   only suspended in the Esapanel: its data stay until the administrator deletes it there.
 * - This Plesk server has its own reseller in the Esapanel, the owner of the API account. Every customer and every
 *   reseller of Plesk is a customer of that reseller, each with its own subscriptions: the customers of a reseller of
 *   Plesk too, apart from it.
 * - The subscriptions of the administrator of Plesk are own subscriptions of the reseller of the server.
 */
class Modules_Esapanel_Sync
{
    /**
     * The id Plesk gives to its administrator, owner of its own subscriptions: its XML API gives no owner (0) for them.
     */
    public const PLESK_ADMIN_ID = 1;

    /**
     * The state of a subscription of the Esapanel that could not be read: nothing of it is changed in this run.
     */
    private const UNKNOWN = 'unknown';

    /** @var int The reseller of this server in the Esapanel, which the API account belongs to. */
    private $serverResellerId;

    /** @var Modules_Esapanel_Store */
    private $store;

    /** @var Modules_Esapanel_Connections */
    private $connections;

    /** @var Modules_Esapanel_Client */
    private $client;

    /** @var string */
    private $prefix;

    /** @var Modules_Esapanel_Modules */
    private $modules;

    /** @var string the connection of this run */
    private $id;

    /** @var array<string, string> what to do with each module in this run */
    private $modes = [];

    /** @var array{customers: array<int, int>, customer_info: array<int, array{name: string, email: string}>, subscriptions: array<int, array<string, array{id: int, plan: int, label: string, suspended_by_us: bool, gone: bool, modules: list<string>}>>, pending: array<int, array{candidate: int, candidate_name: string, name: string, email: string}>, decisions: array<int, int|string>} */
    private $map;

    /** @var array<int, true>|null the subscriptions of Plesk that name the secondary of NSP; null when it is not known */
    private $namesSecondary;

    /** @var array<int, string> the state of the subscriptions in the Esapanel, read once at the start of the run */
    private $states = [];

    /** @var int */
    private $now;

    /** @var array<string, list<string>> the subscriptions refused, by message */
    private $refused = [];

    /** @var array{at: string, customers_created: int, subscriptions_created: int, updated: int, suspended: int, reactivated: int, pending: int, errors: list<string>} */
    private $report;

    public function __construct(Modules_Esapanel_Store $store, Modules_Esapanel_Connections $connections)
    {
        $this->store = $store;
        $this->connections = $connections;
        $this->modules = new Modules_Esapanel_Modules($store);
    }

    /**
     * Bring the Esapanel of a connection in line with Plesk.
     *
     * @param  array{server_guid: string, customers: array<int, array{id: int, login: string, name: string, email: string, active: bool, owner: string}>, subscriptions: array<int, array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}>, name_servers?: array<int, list<string>>, name_servers_error?: string}  $plesk  name_servers: those named by the zones of each subscription, needed when NSP is active
     * @return array{at: string, customers_created: int, subscriptions_created: int, updated: int, suspended: int, reactivated: int, pending: int, errors: list<string>}
     *
     * @throws Modules_Esapanel_Exception when the Esapanel cannot be reached at all, or was connected with another kind of account
     */
    public function run(string $id, array $plesk, ?int $now = null): array
    {
        $this->now = $now ?? time();
        $this->refused = [];
        $this->states = [];
        $this->id = $id;
        $this->modes = [];
        $this->serverResellerId = (int) $this->connections->ofReseller($id)['customer_id'];
        $this->client = $this->connections->client($id);
        $this->prefix = 'plesk:' . $plesk['server_guid'] . ':';
        $this->map = $this->modules->map($id);
        $this->report = ['at' => gmdate('c'), 'customers_created' => 0, 'subscriptions_created' => 0, 'updated' => 0, 'suspended' => 0, 'reactivated' => 0, 'pending' => 0, 'errors' => []];
        $links = $this->modules->links($id);
        $this->namesSecondary = $this->namesSecondary($plesk['name_servers'] ?? null, $plesk['name_servers_error'] ?? null);
        $this->forgetDeleted();

        // A customer chosen again, or removed from Plesk, has no question open any more.
        $this->map['pending'] = [];

        try {
            foreach ($plesk['subscriptions'] as $subscription) {
                try {
                    $this->subscription($subscription, $plesk['customers'], $links);
                } catch (Modules_Esapanel_Exception $exception) {
                    if ($exception->stopsTheRun()) {
                        throw $exception;
                    }

                    $this->refused[$exception->getMessage()][] = $subscription['name'];
                }
            }

            foreach ($this->map['subscriptions'] as $pleskId => $entries) {
                if (isset($plesk['subscriptions'][$pleskId])) {
                    continue;
                }

                foreach ($entries as $module => $mapped) {
                    if ($mapped['gone']) {
                        continue;
                    }

                    try {
                        $this->retire((int) $pleskId, (string) $module);
                    } catch (Modules_Esapanel_Exception $exception) {
                        if ($exception->stopsTheRun()) {
                            throw $exception;
                        }

                        $this->refused[$exception->getMessage()][] = $mapped['label'];
                    }
                }
            }
        } finally {
            foreach ($this->refused as $message => $names) {
                $this->report['errors'][] = self::refusal((string) $message, $names);
            }

            $this->report['pending'] = count($this->map['pending']);
            $this->store->set('map.' . $id, $this->map);
            $this->store->set('report.' . $id, $this->report);
        }

        return $this->report;
    }

    /**
     * The customers of Plesk waiting for the choice of the administrator: link to the customer of the Esapanel with
     * the same email, or create a new one.
     *
     * @return array<int, array{candidate: int, candidate_name: string, name: string, email: string}>
     */
    public function pending(string $id): array
    {
        return (array) (($this->store->get('map.' . $id, [])['pending'] ?? []));
    }

    /**
     * The choice of the administrator for a customer of Plesk: the id of the customer of the Esapanel to link it to, or
     * "new" to create one. It applies at the next synchronization.
     *
     * @param  int|string  $choice
     */
    public function decide(string $id, int $pleskCustomerId, $choice): void
    {
        $map = $this->store->get('map.' . $id, []) + ['decisions' => [], 'pending' => []];
        $map['decisions'][$pleskCustomerId] = $choice === 'new' ? 'new' : (int) $choice;
        unset($map['pending'][$pleskCustomerId]);
        $this->store->set('map.' . $id, $map);
    }

    /**
     * The subscriptions of the Esapanel for a subscription of Plesk: one for each plan chosen among the modules.
     *
     * @param  array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}  $subscription
     * @param  array<int, array{id: int, login: string, name: string, email: string, active: bool, owner: string}>  $customers
     * @param  array<string, array<string, int>>  $links
     *
     * @throws Modules_Esapanel_Exception
     */
    private function subscription(array $subscription, array $customers, array $links): void
    {
        $pleskId = $subscription['id'];
        $wanted = $this->wanted($subscription, $links);

        foreach ($this->map['subscriptions'][$pleskId] ?? [] as $module => $mapped) {
            if (isset($wanted[$module]) || $mapped['gone']) {
                continue;
            }

            if ($this->mode((string) $module) === 'left') {
                // Not used from Plesk any more, or not yet: only the suspension follows.
                $this->followSuspension($subscription, (string) $module);
            } else {
                $this->retire($pleskId, (string) $module);
            }
        }

        if ($wanted === []) {
            return;
        }

        if ($subscription['owner_id'] === self::PLESK_ADMIN_ID || $subscription['owner_id'] === 0) {
            // Of the administrator of Plesk: own subscriptions of the reseller of the server.
            $customerId = $this->serverResellerId;
        } else {
            $customer = $customers[$subscription['owner_id']] ?? null;

            if ($customer === null) {
                throw Modules_Esapanel_Exception::plesk('its customer was not found in Plesk.');
            }

            $customerId = $this->customer($customer);
        }

        if ($customerId === null) {
            return;
        }

        foreach ($wanted as $module => $want) {
            $mapped = $this->map['subscriptions'][$pleskId][$module] ?? null;

            if ($mapped === null || $mapped['gone']) {
                $this->createSubscription($subscription, $customerId, (string) $module, $want['plan'], $want['modules']);
            } else {
                $this->map['subscriptions'][$pleskId][$module]['modules'] = $want['modules'];
                $this->align($subscription, (string) $module, $want['plan']);
            }
        }
    }

    /**
     * The plans a subscription of Plesk should have in the Esapanel, by the module they are kept under: the same plan
     * chosen for more modules is one. A subscription already there keeps its place when the modules of its plan change.
     *
     * @param  array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}  $subscription
     * @param  array<string, array<string, int>>  $links
     * @return array<string, array{plan: int, modules: list<string>}>
     */
    private function wanted(array $subscription, array $links): array
    {
        $byPlan = [];
        $chosen = [];

        foreach ($links as $module => $plans) {
            if (isset($plans[$subscription['plan_guid']]) && $this->mode((string) $module) === 'on' && $this->uses($subscription['id'], (string) $module)) {
                $chosen[$module] = true;
                $byPlan[$plans[$subscription['plan_guid']]][] = (string) $module;
            }
        }

        $wanted = [];

        foreach ($byPlan as $planId => $modules) {
            sort($modules);
            $place = $modules[0];

            foreach ($this->map['subscriptions'][$subscription['id']] ?? [] as $module => $mapped) {
                // Also kept under a module that no longer needs it: another one uses the same plan.
                $samePlan = $mapped['plan'] === $planId && ! isset($chosen[$module]);

                if (! $mapped['gone'] && (in_array($module, $modules, true) || $samePlan)) {
                    $place = (string) $module;

                    break;
                }
            }

            $wanted[$place] = ['plan' => $planId, 'modules' => $modules];
        }

        return $wanted;
    }

    private function mode(string $module): string
    {
        return $this->modes[$module] ?? ($this->modes[$module] = $this->modules->mode($this->id, $module));
    }

    /**
     * Whether a subscription of Plesk uses a module: NSP when a zone names the secondary, and for a day after the last
     * one stopped. The modules to come will have each its own sign.
     */
    private function uses(int $pleskId, string $module): bool
    {
        if ($module !== 'nsp') {
            return true;
        }

        if (isset($this->namesSecondary[$pleskId])) {
            unset($this->map['unused'][$module][$pleskId]);

            return true;
        }

        foreach ($this->map['subscriptions'][$pleskId] ?? [] as $mapped) {
            if (! $mapped['gone'] && in_array($module, $mapped['modules'], true)) {
                $since = $this->map['unused'][$module][$pleskId] ?? $this->now;
                $this->map['unused'][$module][$pleskId] = $since;

                // Past the day the time stays until the suspension succeeds (retire), so that an error does not start it again.
                return $this->now - $since < Modules_Esapanel_Nsp::LEAVE_AFTER;
            }
        }

        unset($this->map['unused'][$module][$pleskId]);

        return false;
    }

    /**
     * The subscriptions of Plesk with a zone that names the secondary. When the Esapanel does not tell its name, or
     * Plesk its zones, NSP makes and suspends nothing in this run: what there is only follows the suspensions of Plesk.
     *
     * @param  array<int, list<string>>|null  $nameServers
     * @param  string|null  $error  why Plesk did not give them
     * @return array<int, true>|null
     *
     * @throws Modules_Esapanel_Exception when the whole run must stop
     */
    private function namesSecondary(?array $nameServers, ?string $error): ?array
    {
        if ($this->mode('nsp') !== 'on') {
            // Switched on again, every subscription has its whole day.
            unset($this->map['unused']['nsp']);

            return null;
        }

        $name = '';

        if ($nameServers === null && $error !== null) {
            $this->report['errors'][] = 'NSP: ' . $error;
        }

        if ($nameServers !== null) {
            try {
                $name = (new Modules_Esapanel_Nsp($this->store, $this->connections))->secondary($this->id, $this->now)['name_server'];
            } catch (Modules_Esapanel_Exception $exception) {
                if ($exception->stopsTheRun()) {
                    throw $exception;
                }

                $this->report['errors'][] = 'NSP: ' . $exception->getMessage();
            }
        }

        if ($name === '') {
            $this->modes['nsp'] = 'left';

            return null;
        }

        return array_fill_keys(array_keys(array_filter($nameServers, function (array $named) use ($name) {
            return in_array($name, $named, true);
        })), true);
    }

    /**
     * Forget the customers and subscriptions deleted in the Esapanel: they are made again when they are needed.
     *
     * @throws Modules_Esapanel_Exception
     */
    private function forgetDeleted(): void
    {
        if ($this->map['subscriptions'] !== []) {
            $this->states = array_column($this->client->all('subscriptions'), 'status', 'id');

            foreach ($this->map['subscriptions'] as $pleskId => $entries) {
                $this->map['subscriptions'][$pleskId] = array_filter($entries, function (array $mapped) {
                    $state = $this->states[$mapped['id']] ?? $this->stateOf('subscriptions/' . $mapped['id'], $mapped['label']);

                    if ($state !== null) {
                        $this->states[$mapped['id']] = $state;
                    }

                    return $state !== null;
                });

                if ($this->map['subscriptions'][$pleskId] === []) {
                    unset($this->map['subscriptions'][$pleskId]);
                }
            }
        }

        if ($this->map['customers'] !== []) {
            $present = array_column($this->client->all('customers'), 'id', 'id');

            foreach ($this->map['customers'] as $pleskId => $customerId) {
                if (! isset($present[$customerId]) && $this->stateOf('customers/' . $customerId, $this->map['customer_info'][$pleskId]['name'] ?? (string) $customerId) === null) {
                    unset($this->map['customers'][$pleskId], $this->map['customer_info'][$pleskId], $this->map['decisions'][$pleskId]);
                }
            }
        }
    }

    /**
     * Something missing from a list, read by itself: a list that lost something is not enough to forget it. Its state, or
     * null when it was deleted; UNKNOWN when it cannot be read, such as after a move to another reseller.
     *
     * @throws Modules_Esapanel_Exception when the whole run must stop
     */
    private function stateOf(string $path, string $name): ?string
    {
        try {
            return (string) ($this->client->call('GET', $path)['status'] ?? self::UNKNOWN);
        } catch (Modules_Esapanel_Exception $exception) {
            if ($exception->status() === 404) {
                return null;
            }

            if ($exception->stopsTheRun()) {
                throw $exception;
            }

            $this->refused[$exception->getMessage()][] = $name;

            return self::UNKNOWN;
        }
    }

    /**
     * One line for the subscriptions, or customers, refused for the same reason.
     *
     * @param  list<string>  $names
     */
    private static function refusal(string $message, array $names): string
    {
        $more = count($names) - 3;

        return implode(', ', array_slice($names, 0, 3)) . ($more > 0 ? ' and ' . $more . ' more' : '') . ': ' . $message;
    }

    /**
     * The customer of the Esapanel for a customer of Plesk; null while the administrator has to choose.
     *
     * @param  array{id: int, login: string, name: string, email: string, active: bool, owner: string}  $customer
     *
     * @throws Modules_Esapanel_Exception
     */
    private function customer(array $customer): ?int
    {
        $pleskId = $customer['id'];
        $reference = $this->prefix . 'customer:' . $pleskId;

        if (isset($this->map['customers'][$pleskId])) {
            $this->updateCustomer($customer, $this->map['customers'][$pleskId]);

            return $this->map['customers'][$pleskId];
        }

        $found = $this->client->call('GET', 'customers', null, ['external_ref' => $reference]);

        if ($found !== []) {
            return $this->remember($customer, (int) $found[0]['id']);
        }

        $decision = $this->map['decisions'][$pleskId] ?? null;

        if (is_int($decision)) {
            $existing = $this->client->call('GET', 'customers/' . $decision);
            $this->client->call('PUT', 'customers/' . $decision, $this->customerBody($existing, ['external_ref' => $reference]));

            return $this->remember($customer, $decision);
        }

        if ($customer['email'] === '') {
            throw Modules_Esapanel_Exception::plesk('its customer ' . $customer['login'] . ' has no email in Plesk.');
        }

        if ($decision !== 'new') {
            $same = array_values(array_filter($this->client->call('GET', 'customers', null, ['email' => $customer['email']]), function (array $candidate) {
                return strpos((string) ($candidate['external_ref'] ?? ''), $this->prefix) !== 0;
            }));

            if ($same !== []) {
                $this->map['pending'][$pleskId] = ['candidate' => (int) $same[0]['id'], 'candidate_name' => (string) $same[0]['name'], 'name' => $customer['name'], 'email' => $customer['email']];

                return null;
            }
        }

        $access = (bool) ($this->store->get('settings', [])['customer_access'] ?? false);
        $body = [
            'name' => $customer['name'],
            'email' => $customer['email'],
            'external_ref' => $reference,
            'owner_name' => $customer['name'],
            'owner_username' => $this->username($customer['login'], $pleskId),
            'owner_email' => $customer['email'],
            'password_mode' => $access ? 'link' : 'password',
        ];

        if (! $access) {
            // Nobody knows this password: the customer reaches the Esapanel only when the administrator gives access.
            $password = bin2hex(random_bytes(20)) . 'Aa1!';
            $body['password'] = $password;
            $body['password_confirmation'] = $password;
        }

        $created = $this->client->call('POST', 'customers', $body);
        $this->report['customers_created']++;

        return $this->remember($customer, (int) $created['id']);
    }

    /**
     * @param  array{id: int, login: string, name: string, email: string, active: bool, owner: string}  $customer
     */
    private function remember(array $customer, int $esapanelId): int
    {
        $this->map['customers'][$customer['id']] = $esapanelId;
        $this->map['customer_info'][$customer['id']] = ['name' => $customer['name'], 'email' => $customer['email']];

        return $esapanelId;
    }

    /**
     * A name or an email changed in Plesk changes in the Esapanel too.
     *
     * @param  array{id: int, login: string, name: string, email: string, active: bool, owner: string}  $customer
     *
     * @throws Modules_Esapanel_Exception
     */
    private function updateCustomer(array $customer, int $esapanelId): void
    {
        $known = $this->map['customer_info'][$customer['id']] ?? null;

        if ($known !== null && $known['name'] === $customer['name'] && $known['email'] === $customer['email']) {
            return;
        }

        $existing = $this->client->call('GET', 'customers/' . $esapanelId);
        $changes = ['name' => $customer['name']];

        if ($customer['email'] !== '') {
            $changes['email'] = $customer['email'];
        }

        $this->client->call('PUT', 'customers/' . $esapanelId, $this->customerBody($existing, $changes));
        $this->remember($customer, $esapanelId);
        $this->report['updated']++;
    }

    /**
     * The body of a change of a customer: the Esapanel wants all its data, so the current ones with the changes.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function customerBody(array $existing, array $changes): array
    {
        $fields = ['company_name', 'name', 'vat_number', 'tax_code', 'email', 'website', 'telephone', 'fax', 'street', 'city', 'stateprov', 'zipcode', 'country', 'notes', 'external_ref', 'status'];
        $body = [];

        foreach ($fields as $field) {
            if (array_key_exists($field, $existing)) {
                $body[$field] = $existing[$field];
            }
        }

        return $changes + $body;
    }

    /**
     * @param  array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}  $subscription
     * @param  list<string>  $modules
     *
     * @throws Modules_Esapanel_Exception
     */
    private function createSubscription(array $subscription, int $customerId, string $module, int $planId, array $modules): void
    {
        $pleskId = $subscription['id'];
        $reference = $this->prefix . 'subscription:' . $pleskId . ':' . $module;
        $current = $this->existing($pleskId, $module, $reference);

        if ($current !== null) {
            $known = $this->map['subscriptions'][$pleskId][$module] ?? null;
            $status = (string) ($current['status'] ?? '');
            $this->states[(int) $current['id']] = $status;
            // Who suspended it: what was known of it, its state only when the correspondence was lost.
            $byUs = $known !== null && $known['id'] === (int) $current['id'] ? $known['suspended_by_us'] : $status === 'suspended';
            $this->map['subscriptions'][$pleskId][$module] = [
                'id' => (int) $current['id'], 'plan' => (int) ($current['service_plan']['id'] ?? 0), 'label' => (string) ($current['label'] ?? ''),
                'suspended_by_us' => $byUs, 'gone' => false, 'modules' => $modules,
            ];
            $this->align($subscription, $module, $planId);

            return;
        }

        try {
            $created = $this->client->call('POST', 'subscriptions', [
                'customer_id' => $customerId,
                'service_plan_id' => $planId,
                'label' => $subscription['name'],
                'external_ref' => $reference,
            ]);
        } catch (Modules_Esapanel_Exception $exception) {
            if ($exception->status() !== 422) {
                throw $exception;
            }

            throw new Modules_Esapanel_Exception('not created. ' . $exception->getMessage() . ' If it is a limit of the reseller of this server, raise it or allow overselling in its subscription in the Esapanel.', 422, $exception->errors());
        }

        $this->map['subscriptions'][$pleskId][$module] = ['id' => (int) $created['id'], 'plan' => $planId, 'label' => $subscription['name'], 'suspended_by_us' => false, 'gone' => false, 'modules' => $modules];
        $this->report['subscriptions_created']++;

        if (! $subscription['active']) {
            $this->suspend($pleskId, $module);
        }
    }

    /**
     * The subscription the Esapanel already has for a subscription of Plesk and a module. Before the 0.5.0 the reference
     * had no module: such a subscription belongs to the modules of its plan.
     *
     * @return array<string, mixed>|null
     *
     * @throws Modules_Esapanel_Exception
     */
    private function existing(int $pleskId, string $module, string $reference): ?array
    {
        $found = $this->client->call('GET', 'subscriptions', null, ['external_ref' => $reference]);

        if ($found !== []) {
            return $found[0];
        }

        $found = $this->client->call('GET', 'subscriptions', null, ['external_ref' => $this->prefix . 'subscription:' . $pleskId]);

        if ($found === [] || ! in_array($module, $this->modules->modulesOf($this->id, (int) ($found[0]['service_plan']['id'] ?? 0)), true)) {
            return null;
        }

        foreach ($this->map['subscriptions'][$pleskId] ?? [] as $other => $mapped) {
            if ($other !== $module && $mapped['id'] === (int) $found[0]['id']) {
                return null;
            }
        }

        return $found[0];
    }

    /**
     * The plan, the name and the suspension of a subscription follow Plesk.
     *
     * @param  array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}  $subscription
     *
     * @throws Modules_Esapanel_Exception
     */
    private function align(array $subscription, string $module, int $planId): void
    {
        $pleskId = $subscription['id'];
        $mapped = $this->map['subscriptions'][$pleskId][$module];

        if (($this->states[$mapped['id']] ?? '') === self::UNKNOWN) {
            return;
        }

        if ($mapped['plan'] !== $planId) {
            $this->client->call('PUT', 'subscriptions/' . $mapped['id'] . '/plan', ['service_plan_id' => $planId, 'overuse_accepted' => true]);
            $this->map['subscriptions'][$pleskId][$module]['plan'] = $planId;
            $this->report['updated']++;
        }

        if ($mapped['label'] !== $subscription['name']) {
            $this->client->call('PUT', 'subscriptions/' . $mapped['id'] . '/services', ['label' => $subscription['name']]);
            $this->map['subscriptions'][$pleskId][$module]['label'] = $subscription['name'];
            $this->report['updated']++;
        }

        $this->followSuspension($subscription, $module);
    }

    /**
     * @param  array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}  $subscription
     *
     * @throws Modules_Esapanel_Exception
     */
    private function followSuspension(array $subscription, string $module): void
    {
        $pleskId = $subscription['id'];
        $mapped = $this->map['subscriptions'][$pleskId][$module];

        if (($this->states[$mapped['id']] ?? '') === self::UNKNOWN) {
            return;
        }

        if (! $subscription['active']) {
            $this->suspend($pleskId, $module);
        } elseif ($mapped['suspended_by_us']) {
            // Changed meanwhile by the administrator of the Esapanel (disabled, or active already): it stays so.
            if (($this->states[$mapped['id']] ?? 'suspended') === 'suspended') {
                $this->client->call('PUT', 'subscriptions/' . $mapped['id'] . '/status', ['status' => 'active']);
                $this->report['reactivated']++;
            }

            $this->map['subscriptions'][$pleskId][$module]['suspended_by_us'] = false;
        }
    }

    /**
     * A subscription no longer wanted: its zones leave the secondary, since a subscription suspended takes no list any
     * more, then it is suspended. Its data stay until the administrator deletes it in the Esapanel.
     *
     * @throws Modules_Esapanel_Exception
     */
    private function retire(int $pleskId, string $module): void
    {
        $mapped = $this->map['subscriptions'][$pleskId][$module];

        if (($this->states[$mapped['id']] ?? '') === self::UNKNOWN) {
            return;
        }

        $sent = (array) ($this->store->get('nsp.' . $this->id, [])['sent'] ?? []);

        if (! $mapped['suspended_by_us'] && ($sent[$mapped['id']]['zones'] ?? 0) > 0) {
            try {
                $this->client->call('PUT', 'subscriptions/' . $mapped['id'] . '/nsp/secondary/zones', ['zones' => []]);
            } catch (Modules_Esapanel_Exception $exception) {
                // Without NSP any more, or suspended there: nothing to empty.
                if (! in_array($exception->status(), [403, 404, 409], true)) {
                    throw $exception;
                }
            }
        }

        $this->suspend($pleskId, $module);
        $this->map['subscriptions'][$pleskId][$module]['gone'] = true;
        unset($this->map['unused'][$module][$pleskId]);
    }

    /**
     * @throws Modules_Esapanel_Exception
     */
    private function suspend(int $pleskId, string $module): void
    {
        $mapped = $this->map['subscriptions'][$pleskId][$module];

        if ($mapped['suspended_by_us']) {
            return;
        }

        if (($this->states[$mapped['id']] ?? 'active') !== 'active') {
            // Already suspended or disabled by the administrator of the Esapanel: it stays so, and is not ours to resume.
            return;
        }

        $this->client->call('PUT', 'subscriptions/' . $mapped['id'] . '/status', ['status' => 'suspended']);
        $this->map['subscriptions'][$pleskId][$module]['suspended_by_us'] = true;
        $this->states[$mapped['id']] = 'suspended';
        $this->report['suspended']++;
    }

    /**
     * The username of the Owner in the Esapanel: from the login of Plesk, with a short mark of the server and of the
     * customer so that two servers with the same login do not clash.
     */
    private function username(string $login, int $pleskId): string
    {
        $base = preg_replace('/[^a-z0-9._-]+/', '-', strtolower($login));
        $base = trim((string) $base, '-._');

        return substr('p-' . ($base === '' ? 'customer' : $base), 0, 80) . '-' . substr(sha1($this->prefix . $pleskId), 0, 6);
    }
}
