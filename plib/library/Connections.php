<?php

/**
 * The Esapanel connected to this Plesk, each with the key of an API account. More than one Esapanel can be connected,
 * for example the secondary DNS from one provider and the backups from another.
 */
class Modules_Esapanel_Connections
{
    /**
     * What the API account must be able to do: create and change customers and subscriptions.
     */
    public const REQUIRED_ACTIONS = [
        '/core/customers.list', '/core/customers.create', '/core/customers.update',
        '/core/subscriptions.list', '/core/subscriptions.create', '/core/subscriptions.update',
        '/core/service_plans.list',
    ];

    /** @var Modules_Esapanel_Store */
    private $store;

    /** @var callable|null */
    private $transport;

    public function __construct(Modules_Esapanel_Store $store, ?callable $transport = null)
    {
        $this->store = $store;
        $this->transport = $transport;
    }

    /**
     * The connections, by id.
     *
     * @return array<string, array{id: string, url: string, account: string, account_id: int, customer_id: int, customer_name: string, tier?: string, modules: list<string>, connected_at: string}>
     */
    public function all(): array
    {
        return (array) $this->store->get('connections', []);
    }

    /**
     * @return array{id: string, url: string, account: string, account_id: int, customer_id: int, customer_name: string, tier?: string, modules: list<string>, connected_at: string}
     *
     * @throws Modules_Esapanel_Exception
     */
    public function find(string $id): array
    {
        $all = $this->all();

        if (! isset($all[$id])) {
            throw new Modules_Esapanel_Exception('This Esapanel is not connected.');
        }

        return $all[$id];
    }

    /**
     * A connection that may work: one made before the 0.4.0, with an account of the administrator of the Esapanel, would
     * make the customers of Plesk its own.
     *
     * @return array{id: string, url: string, account: string, account_id: int, customer_id: int, customer_name: string, tier?: string, modules: list<string>, connected_at: string}
     *
     * @throws Modules_Esapanel_Exception
     */
    public function ofReseller(string $id): array
    {
        $connection = $this->find($id);

        if (($connection['tier'] ?? null) !== 'reseller') {
            throw new Modules_Esapanel_Exception('This Esapanel was connected with an account of its administrator: disconnect it and connect it again with the account of the reseller of this server.', -1);
        }

        return $connection;
    }

    /**
     * The client of a connection.
     *
     * @throws Modules_Esapanel_Exception
     */
    public function client(string $id): Modules_Esapanel_Client
    {
        $connection = $this->find($id);
        $key = $this->store->secret('key.' . $id);

        if ($key === null) {
            throw new Modules_Esapanel_Exception('The key of this Esapanel is missing: connect it again.');
        }

        return new Modules_Esapanel_Client($connection['url'], $key, $this->transport);
    }

    /**
     * Try the address and the key, and keep them: the account must be of the reseller that the administrator of the
     * Esapanel created for this Plesk server, and must be able to manage customers and subscriptions.
     *
     * @return array{id: string, url: string, account: string, account_id: int, customer_id: int, customer_name: string, tier?: string, modules: list<string>, connected_at: string}
     *
     * @throws Modules_Esapanel_Exception
     */
    public function connect(string $url, string $key): array
    {
        $key = trim($key);

        if ($key === '') {
            throw new Modules_Esapanel_Exception('Write the key of the API account.');
        }

        $client = new Modules_Esapanel_Client($url, $key, $this->transport);
        $me = $client->call('GET', 'me');

        if (($me['customer']['tier'] ?? null) !== 'reseller') {
            throw new Modules_Esapanel_Exception('The API account must belong to the reseller of this Plesk server in the Esapanel, not to its administrator or to a customer.');
        }

        $missing = array_values(array_diff(self::REQUIRED_ACTIONS, (array) ($me['actions'] ?? [])));

        if ($missing !== []) {
            throw new Modules_Esapanel_Exception('The role of the API account cannot manage customers and subscriptions: give it the role Hosting panel.');
        }

        $id = substr(sha1($client->url() . '|' . (int) $me['id']), 0, 12);

        if (isset($this->all()[$id])) {
            throw new Modules_Esapanel_Exception('This Esapanel is already connected with this account.');
        }

        $modules = [];

        foreach ($client->call('GET', 'server/modules') as $module) {
            if (! empty($module['active']) && ! empty($module['sellable'])) {
                $modules[] = (string) $module['code'];
            }
        }

        $connection = [
            'id' => $id,
            'url' => $client->url(),
            'account' => (string) ($me['username'] ?? ''),
            'account_id' => (int) $me['id'],
            'customer_id' => (int) $me['customer']['id'],
            'customer_name' => (string) ($me['customer']['name'] ?? ''),
            'tier' => 'reseller',
            'modules' => $modules,
            'connected_at' => gmdate('c'),
        ];

        $this->store->setSecret('key.' . $id, $key);
        $all = $this->all();
        $all[$id] = $connection;
        $this->store->set('connections', $all);

        return $connection;
    }

    /**
     * Read again the modules of an Esapanel: a module added or removed there shows without reinstalling.
     *
     * @throws Modules_Esapanel_Exception
     */
    public function refreshModules(string $id): void
    {
        $modules = [];

        foreach ($this->client($id)->call('GET', 'server/modules') as $module) {
            if (! empty($module['active']) && ! empty($module['sellable'])) {
                $modules[] = (string) $module['code'];
            }
        }

        $all = $this->all();
        $all[$id]['modules'] = $modules;
        $this->store->set('connections', $all);
    }

    /**
     * Forget an Esapanel: the customers and subscriptions created there stay as they are.
     */
    public function disconnect(string $id): void
    {
        $all = $this->all();
        unset($all[$id]);
        $this->store->set('connections', $all);
        $this->store->setSecret('key.' . $id, null);

        foreach (['links.', 'map.', 'report.', 'plans.', 'nsp.', 'modules.', 'secondary.'] as $prefix) {
            $this->store->set($prefix . $id, null);
        }
    }
}
