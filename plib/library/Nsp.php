<?php

/**
 * NSP, the secondary DNS of the Esapanel, for the zones of Plesk that name it among their name servers (NSP 04, N3).
 *
 * - Switched off until the administrator activates it.
 * - A zone goes on the secondary when Plesk serves it as primary and switched on, its zone has an NS record with the name
 *   of the secondary, and its subscription has a plan of the Esapanel with NSP: whoever writes the NS record asks for the
 *   secondary, the administrator of Plesk with the DNS template or the customer in the zone. The subscription of the
 *   Esapanel too is made only then (Sync).
 * - Every 5 minutes the extension reads the zones of Plesk and sends, for each subscription of the Esapanel with NSP, the
 *   whole list of its zones, with their addresses: when the list changed, again after 15 minutes when the Esapanel
 *   refused some zones, and in any case once a day. If Plesk cannot be read, nothing is sent: never half a list.
 * - A zone whose NS record went away stays on the secondary for a day (a DNS template applied by mistake would empty
 *   the list at once); a zone deleted in Plesk, or of a subscription no longer with NSP, leaves at once. The Esapanel
 *   switches a zone off with its copy of 30 days. The records do not pass through the extension: the secondary
 *   transfers the zones from Plesk.
 * - The only change in Plesk: the addresses of the secondary among those allowed to transfer the zones, added when
 *   needed and removed when NSP is switched off.
 */
class Modules_Esapanel_Nsp
{
    /**
     * Seconds after which the same list is sent again, and after which the addresses of the secondary are read again.
     */
    public const RESEND_AFTER = 86400;

    public const SECONDARY_REFRESH = 3600;

    /**
     * Seconds after which a list with refused zones is sent again: the refusal may have gone (a limit raised, a zone
     * moved between subscriptions).
     */
    public const RETRY_REFUSED = 900;

    /**
     * Seconds a zone stays on the secondary after its NS record went away.
     */
    public const LEAVE_AFTER = 86400;

    /** @var Modules_Esapanel_Store */
    private $store;

    /** @var Modules_Esapanel_Connections */
    private $connections;

    public function __construct(Modules_Esapanel_Store $store, Modules_Esapanel_Connections $connections)
    {
        $this->store = $store;
        $this->connections = $connections;
    }

    /**
     * What the extension keeps about NSP for a connection.
     *
     * - axfr_added: where the transfer addresses are those of each zone (Windows), the AXFR records the extension added,
     *   by key of the domain that holds them and address: only those are ever removed;
     * - listed: the zones in the lists, with the id of their subscription of the Esapanel and its label;
     * - leaving: the zones whose NS record went away, with the time it was first missed;
     * - without_plan: the zones with the NS record whose subscription has no plan with NSP;
     * - without_ns: the zones of the subscriptions with NSP that lack the NS record;
     * - unconnected: the zones whose NS records name a name server of this Esapanel that does not take the zones from
     *   this Plesk (not its secondary, nor the secondary of another Esapanel connected here with NSP active), with those
     *   names: the zones are never chained from an Esapanel to its paired secondaries, every Esapanel is connected
     *   directly (decision of 16/12/26).
     *
     * @return array{active: bool, withdrawn: bool, sent: array<int, array{hash: string, at: int, zones: int}>, acl_added: list<string>, axfr_added: array<string, array<string, int>>, secondary: array{addresses: list<string>, name_server: string, name_servers: list<string>, host: string, at: int}|null, results: array<int, array<string, mixed>>, report: array<string, mixed>|null, listed: array<string, array{subscription: int, label: string}>, leaving: array<string, int>, without_plan: list<string>, without_ns: list<string>, unconnected: array<string, list<string>>}
     */
    public function state(string $id): array
    {
        // Apart from the rest, which only the run of NSP changes: the synchronization reads it too.
        $secondary = $this->store->get('secondary.' . $id);

        return ($secondary === null ? [] : ['secondary' => $secondary]) + (array) $this->store->get('nsp.' . $id, []) + [
            'active' => false, 'withdrawn' => false, 'sent' => [], 'acl_added' => [], 'axfr_added' => [], 'secondary' => null, 'results' => [], 'report' => null,
            'listed' => [], 'leaving' => [], 'without_plan' => [], 'without_ns' => [], 'unconnected' => [],
        ];
    }

    /**
     * Whether the Esapanel of a connection offers NSP.
     *
     * @throws Modules_Esapanel_Exception
     */
    public function offered(string $id): bool
    {
        return in_array('nsp', $this->connections->find($id)['modules'], true);
    }

    /**
     * The secondary of an Esapanel, as it describes itself: its name, its addresses and all the name servers of that
     * Esapanel. Read again every SECONDARY_REFRESH.
     *
     * @return array{addresses: list<string>, name_server: string, name_servers: list<string>, host: string, at: int}
     *
     * @throws Modules_Esapanel_Exception
     */
    public function secondary(string $id, ?int $now = null): array
    {
        $now = $now ?? time();
        $known = $this->store->get('secondary.' . $id);

        if ($known !== null && $now - $known['at'] < self::SECONDARY_REFRESH) {
            return $known;
        }

        try {
            $server = $this->connections->client($id)->call('GET', 'nsp/secondary/server');
        } catch (Modules_Esapanel_Exception $exception) {
            if ($exception->status() === 404) {
                throw new Modules_Esapanel_Exception('This Esapanel does not tell the name of its secondary DNS: update it.', 404);
            }

            throw $exception;
        }

        $secondary = [
            'addresses' => array_values((array) ($server['addresses'] ?? [])), 'name_server' => self::normalize((string) ($server['name_server'] ?? '')),
            'name_servers' => array_values(array_map([self::class, 'normalize'], (array) ($server['name_servers'] ?? []))),
            'host' => (string) ($server['host'] ?? ''), 'at' => $now,
        ];
        $this->store->set('secondary.' . $id, $secondary);

        return $secondary;
    }

    public function activate(string $id): void
    {
        $state = $this->state($id);
        $state['active'] = true;
        $state['withdrawn'] = false;
        $this->save($id, $state);
    }

    /**
     * Switch NSP off: the addresses added in Plesk are removed; the zones on the Esapanel are withdrawn (switched off,
     * with the copy of 30 days) or left, answering until the expiry of their SOA. Left, the extension keeps what it
     * sent: activated again, a zone that lost its NS record meanwhile still has its day, and a subscription left
     * without zones gets its empty list.
     *
     * @param  object  $plesk  Modules_Esapanel_Plesk, or the same methods for the tests
     *
     * @throws Modules_Esapanel_Exception
     */
    public function deactivate(string $id, bool $withdraw, $plesk): void
    {
        $state = $this->state($id);

        if ($withdraw) {
            $client = $this->connections->client($id);

            foreach ($state['sent'] as $subscriptionId => $sent) {
                if ($sent['zones'] > 0) {
                    try {
                        $client->call('PUT', 'subscriptions/' . (int) $subscriptionId . '/nsp/secondary/zones', ['zones' => []]);
                    } catch (Modules_Esapanel_Exception $exception) {
                        // Deleted there, or suspended: its zones are off already.
                        if (! in_array($exception->status(), [403, 404, 409], true)) {
                            throw $exception;
                        }
                    }
                }
            }
        }

        $plesk->disallowTransfer($state['acl_added']);
        $report = ['errors' => []];
        $this->revokeTransfers($state, $plesk, [], [], $report);

        if ($report['errors'] !== []) {
            // What is left stays known, to be removed at the next deactivation.
            $this->save($id, $state);

            throw new Modules_Esapanel_Exception(implode(' ', $report['errors']));
        }

        $state['active'] = false;
        // Withdrawn, the next synchronization suspends the subscriptions too; left, they stay as they are.
        $state['withdrawn'] = $withdraw;
        $state['acl_added'] = [];
        $state['unconnected'] = [];

        if ($withdraw) {
            $state['sent'] = [];
            $state['results'] = [];
            $state['listed'] = [];
            $state['leaving'] = [];
        }

        $this->save($id, $state);
    }

    /**
     * The subscriptions of the Esapanel with NSP, by the id of the subscription of Plesk.
     *
     * @return array<int, array{id: int, label: string, suspended: bool}>
     */
    public function subscriptions(string $id): array
    {
        $plans = (array) $this->store->get('plans.' . $id, []);
        $subscriptions = [];

        foreach ((new Modules_Esapanel_Modules($this->store))->map($id)['subscriptions'] as $pleskId => $entries) {
            foreach ($entries as $mapped) {
                if (! $mapped['gone'] && in_array('nsp', $mapped['modules'], true) && in_array('nsp.dns', (array) ($plans[$mapped['plan']] ?? []), true)) {
                    $subscriptions[(int) $pleskId] = ['id' => (int) $mapped['id'], 'label' => (string) $mapped['label'], 'suspended' => (bool) $mapped['suspended_by_us']];
                }
            }
        }

        return $subscriptions;
    }

    /**
     * Read Plesk and send the lists that changed. The report counts the lists sent and keeps the errors.
     *
     * @param  object  $plesk  Modules_Esapanel_Plesk, or the same methods for the tests
     * @return array{at: string, sent: int, errors: list<string>}|null null when NSP is not active
     *
     * @throws Modules_Esapanel_Exception when Plesk cannot be read or the Esapanel does not answer
     */
    public function run(string $id, $plesk, ?int $now = null): ?array
    {
        $now = $now ?? time();
        $state = $this->state($id);

        if (! $state['active']) {
            return null;
        }

        $this->connections->ofReseller($id);
        $report = ['at' => gmdate('c'), 'sent' => 0, 'errors' => []];
        $client = $this->connections->client($id);
        $subscriptions = $this->subscriptions($id);

        try {
            $state['secondary'] = $this->secondary($id, $now);
            $nameServer = $state['secondary']['name_server'];
            $domains = $plesk->domains();
            $servers = $nameServer === '' ? [] : $plesk->nameServers($domains);

            if (! $plesk->transfersByZone()) {
                $missing = array_values(array_diff($state['secondary']['addresses'], $plesk->transferAddresses()));
                $plesk->allowTransfer($missing);
                $state['acl_added'] = array_values(array_unique(array_merge($state['acl_added'], $missing)));
            }

            $lists = [];

            foreach ($subscriptions as $subscription) {
                $lists[$subscription['id']] = ['zones' => [], 'addresses' => [], 'suspended' => $subscription['suspended']];
            }

            $listed = [];
            $leaving = [];
            $withoutPlan = [];
            $withoutNs = [];

            foreach ($domains as $name => $domain) {
                $subscription = $subscriptions[$domain['webspace_id']] ?? null;
                $named = in_array($nameServer, $servers[$name] ?? [], true);

                if ($subscription === null) {
                    if ($named) {
                        $withoutPlan[] = $name;
                    }

                    continue;
                }

                if (! $named) {
                    // Without the NS record: a zone on the secondary leaves after LEAVE_AFTER, any other only waits for it.
                    $since = $state['leaving'][$name] ?? $now;
                    $wasListed = isset($state['listed'][$name]) && $state['listed'][$name]['subscription'] === $subscription['id'];

                    if (! $wasListed || $now - $since >= self::LEAVE_AFTER) {
                        $withoutNs[] = $name;

                        continue;
                    }

                    $leaving[$name] = $since;
                }

                $lists[$subscription['id']]['zones'][] = $name;
                $lists[$subscription['id']]['addresses'][$domain['address']] = true;
                $listed[$name] = ['subscription' => $subscription['id'], 'label' => $subscription['label']];
            }

            if ($plesk->transfersByZone()) {
                // Before the lists: the secondary transfers a zone as soon as it gets it.
                $this->grantTransfers($state, $plesk, $domains, array_keys($listed), $report);
            }

            $state['listed'] = $listed;
            $state['leaving'] = $leaving;
            $state['without_plan'] = $withoutPlan;
            $state['without_ns'] = $withoutNs;
            $state['unconnected'] = $this->unconnected($id, $nameServer, $state['secondary']['name_servers'], $servers);

            // A subscription that no longer has NSP gets an empty list once, so its zones are switched off.
            foreach ($state['sent'] as $subscriptionId => $sent) {
                if (! isset($lists[$subscriptionId])) {
                    $lists[$subscriptionId] = ['zones' => [], 'addresses' => [], 'last' => true];
                }
            }

            foreach ($lists as $subscriptionId => $list) {
                if (! empty($list['suspended'])) {
                    // The Esapanel takes no list for a subscription suspended: it goes when it is active again.
                    continue;
                }

                sort($list['zones']);
                $addresses = array_keys($list['addresses']);
                sort($addresses);
                $hash = sha1(json_encode([$list['zones'], $addresses]));
                $sent = $state['sent'][$subscriptionId] ?? null;

                if ($sent !== null && $sent['hash'] === $hash && $now - $sent['at'] < self::RESEND_AFTER) {
                    continue;
                }

                if ($sent === null && $list['zones'] === []) {
                    continue;
                }

                $body = ['zones' => $list['zones']];

                if ($addresses !== []) {
                    $body['addresses'] = $addresses;
                }

                try {
                    $answer = $client->call('PUT', 'subscriptions/' . $subscriptionId . '/nsp/secondary/zones', $body);
                    $refused = (array) ($answer['refused'] ?? []);
                    $state['results'][$subscriptionId] = ['at' => $now, 'refused' => $refused, 'error' => null];
                    $report['sent']++;

                    if (! empty($list['last'])) {
                        unset($state['sent'][$subscriptionId]);
                    } else {
                        // With refused zones, the same list goes again after RETRY_REFUSED instead of after a day.
                        $at = $refused === [] ? $now : $now - self::RESEND_AFTER + self::RETRY_REFUSED;
                        $state['sent'][$subscriptionId] = ['hash' => $hash, 'at' => $at, 'zones' => count($list['zones'])];
                    }
                } catch (Modules_Esapanel_Exception $exception) {
                    if ($exception->stopsTheRun()) {
                        throw $exception;
                    }

                    if (! empty($list['last']) && in_array($exception->status(), [403, 404, 409], true)) {
                        // Deleted there, or suspended: the synchronization emptied its list before suspending it.
                        unset($state['sent'][$subscriptionId], $state['results'][$subscriptionId]);

                        continue;
                    }

                    $state['results'][$subscriptionId] = ['at' => $now, 'refused' => [], 'error' => $exception->getMessage()];
                    $report['errors'][] = $exception->getMessage();
                }
            }

            if ($plesk->transfersByZone()) {
                // After the lists: the secondary has let the zones go first.
                $this->revokeTransfers($state, $plesk, $domains, array_keys($listed), $report);
            }
        } finally {
            $state['report'] = $report;
            $this->save($id, $state);
        }

        return $report;
    }

    /**
     * Where the transfer addresses are those of each zone: the addresses of the secondary go into the AXFR records of
     * every zone in the lists, those of an alias into its domain. An address already there, added by the administrator
     * or for another secondary, is left as it is and never removed.
     *
     * @param  array<string, mixed>  $state  as state() gives it, changed
     * @param  object  $plesk  Modules_Esapanel_Plesk, or the same methods for the tests
     * @param  array<string, array<string, mixed>>  $domains  as Plesk gives them
     * @param  list<string>  $names  the zones in the lists
     * @param  array{errors: list<string>}  $report  changed
     *
     * @throws Modules_Esapanel_Exception when Plesk cannot be read
     */
    private function grantTransfers(array &$state, $plesk, array $domains, array $names, array &$report): void
    {
        $present = $plesk->transferRecords($domains);

        foreach ($this->sources($domains, $names) as $source => $zone) {
            foreach ($state['secondary']['addresses'] as $address) {
                $address = strtolower($address);

                if (isset($present[$source][$address])) {
                    continue;
                }

                try {
                    $state['axfr_added'][$source][$address] = $plesk->addTransferRecord($source, $address);
                } catch (Modules_Esapanel_Exception $exception) {
                    $report['errors'][] = $zone . ': ' . $exception->getMessage();
                }
            }
        }
    }

    /**
     * The AXFR records the extension added that are no longer needed go away: their zone left the lists, or the
     * secondary no longer has that address. With no zones, all of them.
     *
     * @param  array<string, mixed>  $state  as state() gives it, changed
     * @param  object  $plesk  Modules_Esapanel_Plesk, or the same methods for the tests
     * @param  array<string, array<string, mixed>>  $domains  as Plesk gives them
     * @param  list<string>  $names  the zones in the lists
     * @param  array{errors: list<string>}  $report  changed
     */
    private function revokeTransfers(array &$state, $plesk, array $domains, array $names, array &$report): void
    {
        $needed = $this->sources($domains, $names);
        $addresses = array_map('strtolower', (array) ($state['secondary']['addresses'] ?? []));

        foreach ($state['axfr_added'] as $source => $records) {
            foreach ($records as $address => $recordId) {
                if (isset($needed[$source]) && in_array((string) $address, $addresses, true)) {
                    continue;
                }

                try {
                    $plesk->removeTransferRecord((int) $recordId);
                    unset($state['axfr_added'][$source][$address]);
                } catch (Modules_Esapanel_Exception $exception) {
                    $report['errors'][] = $exception->getMessage();
                }
            }

            if ($state['axfr_added'][$source] === []) {
                unset($state['axfr_added'][$source]);
            }
        }
    }

    /**
     * The domains that hold the records of some zones: a domain itself, the domain of an alias.
     *
     * @param  array<string, array<string, mixed>>  $domains
     * @param  list<string>  $names
     * @return array<string, string> the name of the zone by key of the domain that holds its records
     */
    private function sources(array $domains, array $names): array
    {
        $sources = [];

        foreach ($names as $name) {
            if (isset($domains[$name])) {
                $sources[$domains[$name]['parent'] ?? $domains[$name]['key']] = $domains[$name]['parent_name'] ?? $name;
            }
        }

        return $sources;
    }

    /**
     * The zones the Esapanel refused, with their reason, from the answers to the last lists.
     *
     * @param  array<string, mixed>  $state  as state() gives it
     * @return array<string, string> by zone
     */
    public static function refused(array $state): array
    {
        $refused = [];

        foreach ($state['results'] as $result) {
            foreach ((array) $result['refused'] as $zone) {
                $refused[(string) $zone['zone']] = (string) $zone['reason'];
            }
        }

        return $refused;
    }

    /**
     * The zones that name a name server of this Esapanel that does not take their zones from this Plesk, with those names.
     *
     * @param  list<string>  $esapanelNames  all the name servers of this Esapanel
     * @param  array<string, list<string>>  $servers  the NS records of the zones of Plesk
     * @return array<string, list<string>>
     */
    private function unconnected(string $id, string $nameServer, array $esapanelNames, array $servers): array
    {
        $direct = [$nameServer];

        foreach (array_keys($this->connections->all()) as $other) {
            $state = $this->state((string) $other);

            if ((string) $other !== $id && $state['active'] && $state['secondary'] !== null) {
                $direct[] = self::normalize((string) $state['secondary']['name_server']);
            }
        }

        $notDirect = array_values(array_diff($esapanelNames, $direct));
        $unconnected = [];

        foreach ($servers as $zone => $names) {
            $named = array_values(array_intersect($notDirect, $names));

            if ($named !== []) {
                $unconnected[(string) $zone] = $named;
            }
        }

        ksort($unconnected);

        return $unconnected;
    }

    private static function normalize(string $name): string
    {
        return strtolower(rtrim(trim($name), '.'));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function save(string $id, array $state): void
    {
        unset($state['secondary']);
        $this->store->set('nsp.' . $id, $state);
    }
}
