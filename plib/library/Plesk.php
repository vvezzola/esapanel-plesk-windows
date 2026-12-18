<?php

/**
 * What the extension reads from Plesk, through its XML API: the server, the service plans, the customers, the
 * resellers and the subscriptions. Only names, addresses and states: never the passwords Plesk returns with them.
 */
class Modules_Esapanel_Plesk
{
    /**
     * The state of the server for the synchronization.
     *
     * @return array{server_guid: string, customers: array<int, array{id: int, login: string, name: string, email: string, active: bool, owner: string}>, subscriptions: array<int, array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}>}
     */
    public function snapshot(): array
    {
        return [
            'server_guid' => $this->serverGuid(),
            'customers' => $this->customers(),
            'subscriptions' => $this->subscriptions(),
        ];
    }

    public function serverGuid(): string
    {
        return (string) $this->call('<server><get><gen_info/></get></server>')->server->get->result->gen_info->server_guid;
    }

    /**
     * The service plans of the administrator and of every reseller, to link them to the plans of the Esapanel. Plesk
     * gives those of a reseller only when asked by its login. A list that cannot be read stops the whole reading: a plan
     * missing from the page would be unlinked when the page is saved.
     *
     * @return array<string, array{guid: string, name: string, owner: string}> by guid (owner: the name of the reseller, empty for the administrator)
     *
     * @throws Modules_Esapanel_Exception
     */
    public function plans(): array
    {
        $owners = ['' => ''];

        foreach ($this->resellers() as $reseller) {
            $owners[$reseller['login']] = $reseller['name'];
        }

        $plans = [];

        foreach ($owners as $login => $name) {
            $owner = $login === '' ? '' : '<owner-login>' . htmlspecialchars((string) $login, ENT_XML1) . '</owner-login>';

            foreach ($this->call('<service-plan><get><filter/>' . $owner . '</get></service-plan>')->{'service-plan'}->get->result as $result) {
                if ($this->nothingFound($result)) {
                    continue;
                }

                $this->ok($result);

                // An owner without plans: a result without a plan.
                if ((string) $result->guid !== '') {
                    $plans[(string) $result->guid] = ['guid' => (string) $result->guid, 'name' => (string) $result->name, 'owner' => $name];
                }
            }
        }

        return $plans;
    }

    /**
     * Who can own a subscription, besides the administrator: the customers, also those of the resellers, and the
     * resellers themselves. Plesk numbers them together: an id is of one only.
     *
     * @return array<int, array{id: int, login: string, name: string, email: string, active: bool, owner: string}> by id (owner: the login of the administrator or of the reseller it belongs to)
     *
     * @throws Modules_Esapanel_Exception
     */
    public function customers(): array
    {
        return $this->clients('customer', 'gen_info') + $this->resellers();
    }

    /**
     * The resellers. An edition of Plesk without them may refuse the question: there a refusal means none.
     *
     * @return array<int, array{id: int, login: string, name: string, email: string, active: bool, owner: string}>
     *
     * @throws Modules_Esapanel_Exception
     */
    private function resellers(): array
    {
        try {
            return $this->clients('reseller', 'gen-info');
        } catch (Modules_Esapanel_Exception $exception) {
            $allowed = (new pm_License())->getProperty('can-manage-resellers');

            // Only a clear no: when the licence does not tell, a list that fails must not look empty.
            if ($allowed === null || filter_var($allowed, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false) {
                throw $exception;
            }

            return [];
        }
    }

    /**
     * @param  string  $kind  customer or reseller
     * @param  string  $info  the name Plesk gives to the general data of that kind
     * @return array<int, array{id: int, login: string, name: string, email: string, active: bool, owner: string}>
     *
     * @throws Modules_Esapanel_Exception
     */
    private function clients(string $kind, string $info): array
    {
        $clients = [];

        foreach ($this->call('<' . $kind . '><get><filter/><dataset><' . $info . '/></dataset></get></' . $kind . '>')->{$kind}->get->result as $result) {
            if ($this->nothingFound($result)) {
                continue;
            }

            $this->ok($result);

            // None of that kind: a result without an id.
            if ((int) $result->id === 0) {
                continue;
            }

            $data = $result->data->{$info};
            $name = trim((string) $data->cname) !== '' ? trim((string) $data->cname) : trim((string) $data->pname);
            $clients[(int) $result->id] = [
                'id' => (int) $result->id,
                'login' => (string) $data->login,
                'name' => $name,
                'email' => trim((string) $data->email),
                'active' => (int) $data->status === 0,
                'owner' => (string) $data->{'owner-login'} !== '' ? (string) $data->{'owner-login'} : 'admin',
            ];
        }

        return $clients;
    }

    /**
     * The subscriptions (webspaces), with the plan they follow: none when the subscription is custom. One that cannot be
     * read stops the whole reading: left out, it would look removed from Plesk and be suspended in the Esapanel.
     *
     * @return array<int, array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}>
     *
     * @throws Modules_Esapanel_Exception
     */
    public function subscriptions(): array
    {
        $subscriptions = [];

        foreach ($this->call('<webspace><get><filter/><dataset><gen_info/><subscriptions/></dataset></get></webspace>')->webspace->get->result as $result) {
            if ($this->nothingFound($result)) {
                continue;
            }

            $this->ok($result);

            // None at all: a result without an id.
            if ((int) $result->id === 0) {
                continue;
            }

            $info = $result->data->gen_info;
            $subscriptions[(int) $result->id] = [
                'id' => (int) $result->id,
                'name' => (string) $info->name,
                'owner_id' => (int) $info->{'owner-id'},
                'active' => (int) $info->status === 0,
                'plan_guid' => (string) ($result->data->subscriptions->subscription->plan->{'plan-guid'} ?? ''),
            ];
        }

        return $subscriptions;
    }

    /**
     * The domains of Plesk whose zone is served by Plesk as primary and switched on: subscriptions, added domains,
     * subdomains with a zone of their own, domain aliases. Each with the subscription it belongs to and the address of
     * Plesk its zone is transferred from. A domain whose zone cannot be read stops the whole reading: never half a list.
     *
     * @return array<string, array{key: string, name: string, webspace_id: int, address: string, parent: string|null, parent_name: string|null}> by name (parent and parent_name: the key and the name of the domain of an alias)
     *
     * @throws Modules_Esapanel_Exception
     */
    public function domains(): array
    {
        $domains = [];

        foreach ($this->call('<webspace><get><filter/><dataset><gen_info/></dataset></get></webspace>')->webspace->get->result as $result) {
            if ($this->nothingFound($result)) {
                continue;
            }

            $this->ok($result);

            // None at all: a result without an id.
            if ((int) $result->id === 0) {
                continue;
            }

            $domains['site:' . (int) $result->id] = ['name' => strtolower((string) $result->data->gen_info->name), 'webspace_id' => (int) $result->id, 'address' => (string) $result->data->gen_info->dns_ip_address];
        }

        foreach ($this->call('<site><get><filter/><dataset><gen_info/></dataset></get></site>')->site->get->result as $result) {
            if ($this->nothingFound($result)) {
                continue;
            }

            $this->ok($result);

            // None at all: a result without an id.
            if ((int) $result->id === 0) {
                continue;
            }

            $info = $result->data->gen_info;
            $domains['site:' . (int) $result->id] = ['name' => strtolower((string) $info->name), 'webspace_id' => (int) $info->{'webspace-id'}, 'address' => (string) $info->dns_ip_address];
        }

        $domains = $this->withServerAddresses($domains);

        foreach ($this->call('<site-alias><get><filter/></get></site-alias>')->{'site-alias'}->get->result as $result) {
            if ($this->nothingFound($result)) {
                continue;
            }

            $this->ok($result);

            // None at all: a result without an id.
            if ((int) $result->id === 0) {
                continue;
            }

            $parent = $domains['site:' . (int) $result->info->{'site-id'}] ?? null;

            if ($parent !== null) {
                $domains['alias:' . (int) $result->id] = ['name' => strtolower((string) $result->info->name), 'webspace_id' => $parent['webspace_id'], 'address' => $parent['address'], 'parent' => 'site:' . (int) $result->info->{'site-id'}, 'parent_name' => $parent['name']];
            }
        }

        $active = [];

        foreach (['site' => 'site-id', 'alias' => 'site-alias-id'] as $kind => $tag) {
            $ids = [];

            foreach (array_keys($domains) as $key) {
                if (strpos($key, $kind . ':') === 0) {
                    $ids[] = '<' . $tag . '>' . (int) substr($key, strlen($kind) + 1) . '</' . $tag . '>';
                }
            }

            if ($ids === []) {
                continue;
            }

            foreach ($this->call('<dns><get><filter>' . implode('', $ids) . '</filter></get></dns>')->dns->get->result as $result) {
                $this->ok($result);
                $key = $kind . ':' . (int) $result->{$tag};

                if (isset($domains[$key]) && (string) $result->zone_type === 'master' && (string) $result->zone_status === 'enabled') {
                    // The values of the domain win: an alias keeps its parent.
                    $active[$domains[$key]['name']] = $domains[$key] + ['key' => $key, 'parent' => null, 'parent_name' => null];
                }
            }
        }

        ksort($active);

        return $active;
    }

    /**
     * The domains with an address of this server. Plesk gives the address the records of a domain point to, which is of
     * another server when only the DNS is here (its site elsewhere, or a forwarding): the secondary would ask that one
     * for the zone. Such a domain takes the address most of the others have, or else the first of the server.
     *
     * @param  array<string, array{name: string, webspace_id: int, address: string}>  $domains
     * @return array<string, array{name: string, webspace_id: int, address: string}>
     *
     * @throws Modules_Esapanel_Exception
     */
    private function withServerAddresses(array $domains): array
    {
        if ($domains === []) {
            return $domains;
        }

        $own = $this->serverAddresses();
        $used = [];

        foreach ($domains as $domain) {
            if (isset($own[self::packed($domain['address'])])) {
                $used[$domain['address']] = ($used[$domain['address']] ?? 0) + 1;
            }
        }

        $usual = $used === [] ? reset($own) : (string) array_search(max($used), $used, true);

        foreach ($domains as $key => $domain) {
            if (! isset($own[self::packed($domain['address'])])) {
                $domains[$key]['address'] = $usual;
            }
        }

        return $domains;
    }

    /**
     * The addresses of this server, also the public ones of those behind a NAT. First those to be reached at: the
     * public address instead of the private one, IPv4 before IPv6.
     *
     * @return non-empty-array<string, string> by address in binary form, as the same IPv6 address can be written in more ways
     *
     * @throws Modules_Esapanel_Exception
     */
    private function serverAddresses(): array
    {
        $result = $this->call('<ip><get/></ip>')->ip->get->result;
        $this->ok($result);
        $reached = ['v4' => [], 'v6' => []];
        $private = [];

        foreach ($result->addresses->ip_info as $info) {
            $address = trim((string) $info->ip_address);
            $public = trim((string) $info->public_ip_address);

            if ($public !== '' && $public !== $address) {
                $private[] = $address;
                $address = $public;
            }

            $reached[strpos($address, ':') === false ? 'v4' : 'v6'][] = $address;
        }

        $addresses = [];

        foreach (array_merge($reached['v4'], $reached['v6'], $private) as $address) {
            if (self::packed($address) !== '') {
                $addresses[self::packed($address)] = $address;
            }
        }

        if ($addresses === []) {
            throw Modules_Esapanel_Exception::plesk('Plesk did not tell the addresses of this server.');
        }

        return $addresses;
    }

    /**
     * An address in binary form, empty when it is not an address.
     */
    private static function packed(string $address): string
    {
        return filter_var($address, FILTER_VALIDATE_IP) === false ? '' : (string) inet_pton($address);
    }

    /**
     * The name servers written in the zones of some domains (their NS records at the top of the zone).
     *
     * @param  array<string, array{key: string, name: string, webspace_id: int, address: string, parent: string|null, parent_name: string|null}>  $domains  as domains() gives them
     * @return array<string, list<string>> by name of the domain, the names of the servers without the final dot
     *
     * @throws Modules_Esapanel_Exception
     */
    public function nameServers(array $domains): array
    {
        // The records of an alias are those of its domain, with the name of the alias: Plesk reads them by domain only.
        $sites = [];

        foreach ($domains as $domain) {
            $source = $domain['parent'] ?? $domain['key'];
            $sites[(int) substr($source, strlen('site:'))] = true;
        }

        $byHost = [];

        if ($sites !== []) {
            $filter = implode('', array_map(function (int $id) {
                return '<site-id>' . $id . '</site-id>';
            }, array_keys($sites)));

            foreach ($this->call('<dns><get_rec><filter>' . $filter . '</filter></get_rec></dns>')->dns->get_rec->result as $result) {
                // A zone without records is not an error; any other refusal stops the reading: NSP decides on it.
                if ($this->nothingFound($result)) {
                    continue;
                }

                $this->ok($result);

                if ((string) $result->data->type === 'NS') {
                    $byHost[strtolower(rtrim((string) $result->data->host, '.'))][] = strtolower(rtrim((string) $result->data->value, '.'));
                }
            }
        }

        $servers = [];

        foreach ($domains as $domain) {
            $servers[$domain['name']] = $byHost[$domain['parent_name'] ?? $domain['name']] ?? [];
        }

        return $servers;
    }

    /**
     * The name servers named by the zones of each subscription: those of all its domains served by Plesk.
     *
     * @return array<int, list<string>> by id of the subscription
     *
     * @throws Modules_Esapanel_Exception
     */
    public function nameServersBySubscription(): array
    {
        $domains = $this->domains();
        $named = [];

        foreach ($this->nameServers($domains) as $name => $servers) {
            $id = $domains[$name]['webspace_id'];
            $named[$id] = array_values(array_unique(array_merge($named[$id] ?? [], $servers)));
        }

        return $named;
    }

    /**
     * Whether the addresses allowed to transfer a zone are those of the zone itself, its AXFR records, instead of one
     * list for the whole server. So on Windows: Microsoft DNS lets a zone be transferred only by the addresses of its
     * AXFR records and notifies its changes to them, not to its name servers; the list of Transfer Restrictions only
     * fills the AXFR records of the zones created after it, and the XML API refuses get_acl.
     */
    public function transfersByZone(): bool
    {
        return pm_ProductInfo::isWindows();
    }

    /**
     * The AXFR records of the zones of some domains: those of an alias are those of its domain.
     *
     * @param  array<string, array{key: string, name: string, webspace_id: int, address: string, parent: string|null, parent_name: string|null}>  $domains  as domains() gives them
     * @return array<string, array<string, int>> by key of the domain that holds the records (site:<id>), the id of the record by address
     *
     * @throws Modules_Esapanel_Exception
     */
    public function transferRecords(array $domains): array
    {
        $sites = [];

        foreach ($domains as $domain) {
            $sites[(int) substr($domain['parent'] ?? $domain['key'], strlen('site:'))] = true;
        }

        $records = [];

        if ($sites === []) {
            return $records;
        }

        $filter = implode('', array_map(function (int $id) {
            return '<site-id>' . $id . '</site-id>';
        }, array_keys($sites)));

        foreach ($this->call('<dns><get_rec><filter>' . $filter . '</filter></get_rec></dns>')->dns->get_rec->result as $result) {
            if ($this->nothingFound($result)) {
                continue;
            }

            $this->ok($result);

            if ((string) $result->data->type === 'AXFR') {
                $records['site:' . (int) $result->data->{'site-id'}][strtolower(trim((string) $result->data->value))] = (int) $result->id;
            }
        }

        return $records;
    }

    /**
     * Allow one address to transfer the zone of a domain, and be notified of its changes.
     *
     * @param  string  $source  the key of the domain that holds the records (site:<id>)
     * @return int the id of the record
     *
     * @throws Modules_Esapanel_Exception
     */
    public function addTransferRecord(string $source, string $address): int
    {
        $result = $this->call('<dns><add_rec><site-id>' . (int) substr($source, strlen('site:')) . '</site-id><type>AXFR</type><host></host><value>'
            . htmlspecialchars($address, ENT_XML1) . '</value></add_rec></dns>')->dns->add_rec->result;
        $this->ok($result);

        return (int) $result->id;
    }

    /**
     * Remove one AXFR record added by addTransferRecord. One already gone is not an error.
     *
     * @throws Modules_Esapanel_Exception
     */
    public function removeTransferRecord(int $recordId): void
    {
        $result = $this->call('<dns><del_rec><filter><id>' . $recordId . '</id></filter></del_rec></dns>')->dns->del_rec->result;

        if (! $this->nothingFound($result)) {
            $this->ok($result);
        }
    }

    /**
     * The addresses allowed to transfer the zones of Plesk.
     *
     * @return list<string>
     *
     * @throws Modules_Esapanel_Exception
     */
    public function transferAddresses(): array
    {
        $hosts = [];

        foreach ($this->call('<dns><get_acl><filter/></get_acl></dns>')->dns->get_acl->result->host as $host) {
            $hosts[] = (string) $host;
        }

        return $hosts;
    }

    /**
     * @param  list<string>  $addresses
     *
     * @throws Modules_Esapanel_Exception
     */
    public function allowTransfer(array $addresses): void
    {
        if ($addresses !== []) {
            $this->changeAcl('add_to_acl', $addresses);
        }
    }

    /**
     * @param  list<string>  $addresses
     *
     * @throws Modules_Esapanel_Exception
     */
    public function disallowTransfer(array $addresses): void
    {
        if ($addresses !== []) {
            $this->changeAcl('remove_from_acl', $addresses);
        }
    }

    /**
     * @param  list<string>  $addresses
     *
     * @throws Modules_Esapanel_Exception
     */
    private function changeAcl(string $operation, array $addresses): void
    {
        $hosts = implode('', array_map(function (string $address) {
            return '<host>' . htmlspecialchars($address, ENT_XML1) . '</host>';
        }, $addresses));

        foreach ($this->call('<dns><' . $operation . '><filter>' . $hosts . '</filter></' . $operation . '></dns>')->dns->{$operation}->result as $result) {
            $this->ok($result);
        }
    }

    /**
     * The answer of Plesk to a list that is empty: "object not found" (1013).
     */
    private function nothingFound(SimpleXMLElement $result): bool
    {
        return (string) $result->status !== 'ok' && (int) $result->errcode === 1013;
    }

    /**
     * @throws Modules_Esapanel_Exception
     */
    private function ok(SimpleXMLElement $result): void
    {
        if ((string) $result->status !== 'ok') {
            throw Modules_Esapanel_Exception::plesk('Plesk refused a request of its API: ' . (string) $result->errtext);
        }
    }

    /**
     * @throws Modules_Esapanel_Exception
     */
    private function call(string $request): SimpleXMLElement
    {
        try {
            $answer = pm_ApiRpc::getService()->call($request);
        } catch (Exception $exception) {
            throw Modules_Esapanel_Exception::plesk('Plesk refused a request of its API: ' . $exception->getMessage());
        }

        if (! $answer instanceof SimpleXMLElement) {
            throw Modules_Esapanel_Exception::plesk('Plesk did not answer its API.');
        }

        if (isset($answer->system->status) && (string) $answer->system->status === 'error') {
            throw Modules_Esapanel_Exception::plesk('Plesk refused a request of its API: ' . (string) $answer->system->errtext);
        }

        return $answer;
    }
}
