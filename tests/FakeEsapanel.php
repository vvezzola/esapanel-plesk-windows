<?php

/**
 * An Esapanel in memory, for the tests: it answers the calls of the API v1 that the extension makes, with the same
 * shapes, and records them.
 */
class FakeEsapanel
{
    /** @var list<string> all the name servers of the Esapanel, the first one its own */
    public $nameServers = ['ns2.example.net', 'ns3.example.net'];

    /** @var array<string, mixed> */
    public $me = [
        'id' => 4, 'username' => 'api-plesk', 'role' => 'hosting_panel',
        'customer' => ['id' => 7, 'name' => 'Plesk server', 'tier' => 'reseller'],
        'actions' => Modules_Esapanel_Connections::REQUIRED_ACTIONS,
    ];

    /** @var array<int, array<string, mixed>> */
    public $customers = [];

    /** @var array<int, array<string, mixed>> */
    public $subscriptions = [];

    /** @var list<array<string, mixed>> the plans, as GET plans gives them */
    public $plans = [];

    /** @var list<string> */
    public $calls = [];

    /** @var array<int, array<string, mixed>> the last list of zones received, by subscription */
    public $zones = [];

    /** @var list<string> zones another primary already has */
    public $taken = [];

    /** @var int|null the status GET plans answers, to simulate a failure of that call only */
    public $plansDown = null;

    /** @var int|null the status every call answers, to simulate a panel that does not answer */
    public $down = null;

    /** @var array<string, array{0: int, 1: string}> the answers kept by Idempotency-Key, as the Esapanel does for a day */
    private $kept = [];

    /** @var string|null the error of every creation, to simulate a refusal whose cause is removed later */
    public $refusal = null;

    /** @var string|null the error of the creation of a subscription only */
    public $subscriptionRefusal = null;

    /** @var bool an Esapanel that does not tell its secondary without a subscription (before 1.1) */
    public $old = false;

    /** @var bool the list of the subscriptions comes without its elements */
    public $listIncomplete = false;

    /** @var bool a subscription cannot be read by itself */
    public $subscriptionForbidden = false;

    /** @var int */
    private $next = 100;

    /**
     * @param  list<string>  $headers
     * @return array{0: int, 1: string}
     */
    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $key = implode('', preg_grep('/^Idempotency-Key:/', $headers));

        if ($key !== '') {
            return $this->kept[$key] = $this->kept[$key] ?? $this->answer($method, $url, $body);
        }

        return $this->answer($method, $url, $body);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function answer(string $method, string $url, ?string $body): array
    {
        $parts = parse_url($url);
        parse_str($parts['query'] ?? '', $query);
        $path = substr($parts['path'], strlen('/api/v1/'));
        $data = $body === null ? [] : json_decode($body, true);
        $this->calls[] = $method . ' ' . $path;

        if ($this->down !== null) {
            return [$this->down, json_encode(['message' => 'down'])];
        }

        if ($method === 'POST' && $this->refusal !== null) {
            return [422, json_encode(['message' => $this->refusal])];
        }

        if ($method === 'GET' && $path === 'me') {
            return $this->ok($this->me);
        }

        if ($method === 'GET' && $path === 'server/modules') {
            return $this->ok([['code' => 'nsp', 'active' => true, 'sellable' => true], ['code' => 'lsp', 'active' => false, 'sellable' => false]]);
        }

        if ($method === 'GET' && $path === 'plans') {
            if ($this->plansDown !== null) {
                return [$this->plansDown, json_encode(['message' => 'Server Error'])];
            }

            return $this->ok($this->plans);
        }

        if ($method === 'GET' && $path === 'customers') {
            return $this->ok(array_values(array_filter($this->customers, function (array $customer) use ($query) {
                return (! isset($query['external_ref']) || $customer['external_ref'] === $query['external_ref'])
                    && (! isset($query['email']) || strtolower($customer['email']) === strtolower($query['email']));
            })), true);
        }

        if ($method === 'POST' && $path === 'customers') {
            foreach ($this->customers as $customer) {
                if ($customer['owner_email'] === $data['owner_email']) {
                    return [422, json_encode(['message' => 'The owner email has already been taken.', 'errors' => ['owner_email' => ['taken']]])];
                }
            }

            $id = $this->next++;
            $this->customers[$id] = ['id' => $id, 'status' => 'active', 'notes' => null] + $data;

            return [201, json_encode(['data' => $this->customers[$id]])];
        }

        if (preg_match('#^customers/(\d+)$#', $path, $match)) {
            $id = (int) $match[1];

            if (! isset($this->customers[$id])) {
                return [404, json_encode(['message' => 'Not found.'])];
            }

            if ($method === 'PUT') {
                $this->customers[$id] = $data + $this->customers[$id];
            }

            return $this->ok($this->customers[$id]);
        }

        if (preg_match('#^subscriptions/(\d+)$#', $path, $match) && $method === 'GET') {
            if ($this->subscriptionForbidden) {
                return [403, json_encode(['message' => 'This action is unauthorized.'])];
            }

            return isset($this->subscriptions[(int) $match[1]]) ? $this->ok($this->subscriptions[(int) $match[1]]) : [404, json_encode(['message' => 'Not found.'])];
        }

        if ($method === 'GET' && $path === 'subscriptions') {
            return $this->ok(array_values(array_filter($this->subscriptions, function (array $subscription) use ($query) {
                return ! ($this->listIncomplete && ! isset($query['external_ref'])) && (! isset($query['external_ref']) || $subscription['external_ref'] === $query['external_ref']);
            })), true);
        }

        if ($method === 'POST' && $path === 'subscriptions') {
            if ($this->subscriptionRefusal !== null) {
                return [422, json_encode(['message' => $this->subscriptionRefusal])];
            }

            $id = $this->next++;
            $this->subscriptions[$id] = ['id' => $id, 'status' => 'active', 'customer_id' => $data['customer_id'], 'label' => $data['label'], 'external_ref' => $data['external_ref'], 'service_plan' => ['id' => $data['service_plan_id']]];

            return [201, json_encode(['data' => $this->subscriptions[$id]])];
        }

        if (preg_match('#^subscriptions/(\d+)/(status|plan|services)$#', $path, $match) && $method === 'PUT') {
            $id = (int) $match[1];

            if (! isset($this->subscriptions[$id])) {
                return [404, json_encode(['message' => 'Not found.'])];
            }

            if ($match[2] === 'status') {
                $this->subscriptions[$id]['status'] = $data['status'];
            } elseif ($match[2] === 'plan') {
                $this->subscriptions[$id]['service_plan'] = ['id' => $data['service_plan_id']];
            } else {
                $this->subscriptions[$id]['label'] = $data['label'];
            }

            return $this->ok($this->subscriptions[$id]);
        }

        if ($method === 'GET' && $path === 'nsp/secondary/server' && ! $this->old) {
            return $this->ok(['host' => 'ns.example.net', 'name_server' => 'ns2.example.net', 'name_servers' => $this->nameServers, 'addresses' => ['198.51.100.53']]);
        }

        if (preg_match('#^subscriptions/(\d+)/nsp/secondary/zones$#', $path, $match)) {
            $id = (int) $match[1];

            if (! isset($this->subscriptions[$id])) {
                return [404, json_encode(['message' => 'Not found.'])];
            }

            if ($this->subscriptions[$id]['status'] !== 'active') {
                return [409, json_encode(['message' => 'The subscription is not active.'])];
            }

            if ($method === 'PUT') {
                $this->zones[$id] = $data;
                $refused = array_values(array_map(function (string $zone) {
                    return ['zone' => $zone, 'reason' => 'another primary has it'];
                }, array_intersect($data['zones'], $this->taken)));

                return $this->ok(['added' => [], 'refused' => $refused, 'switched_off' => [], 'zones' => count($data['zones'])]);
            }
        }

        return [404, json_encode(['message' => 'No route ' . $method . ' ' . $path])];
    }

    /**
     * @param  mixed  $data
     * @return array{0: int, 1: string}
     */
    private function ok($data, bool $paginated = false): array
    {
        return [200, json_encode(['data' => $data] + ($paginated ? ['meta' => ['last_page' => 1]] : []))];
    }
}
