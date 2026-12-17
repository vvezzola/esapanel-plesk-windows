<?php

/**
 * The parts of Plesk that NSP reads and changes, in memory.
 */
class FakePlesk
{
    /** @var array<string, array{key: string, name: string, webspace_id: int, address: string}> */
    public $domains = [];

    /** @var array<string, list<string>> the name servers in the NS records of each zone */
    public $ns = [];

    /** @var list<string> */
    public $acl = [];

    /** @var bool false: like Plesk on Windows, the transfer addresses are not read nor changed */
    public $managesTransfers = true;

    /** @var bool */
    public $broken = false;

    /** @var bool the records cannot be read */
    public $recordsBroken = false;

    /**
     * @param  list<string>  $ns  the name servers in its NS records
     */
    public function add(string $name, int $webspaceId, array $ns = ['ns1.example.com'], string $address = '203.0.113.10'): void
    {
        $this->domains[$name] = ['key' => 'site:' . (count($this->domains) + 1), 'name' => $name, 'webspace_id' => $webspaceId, 'address' => $address, 'parent' => null, 'parent_name' => null];
        $this->ns[$name] = $ns;
        ksort($this->domains);
    }

    /**
     * @param  array<string, array<string, mixed>>  $domains
     * @return array<string, list<string>>
     */
    public function nameServers(array $domains): array
    {
        if ($this->recordsBroken) {
            throw Modules_Esapanel_Exception::plesk('Plesk refused a request of its API: records');
        }

        $servers = [];

        foreach (array_keys($domains) as $name) {
            $servers[$name] = $this->ns[$name] ?? [];
        }

        return $servers;
    }

    /**
     * @return array<string, array{key: string, name: string, webspace_id: int, address: string}>
     */
    public function domains(): array
    {
        if ($this->broken) {
            throw Modules_Esapanel_Exception::plesk('Plesk refused a request of its API: broken');
        }

        return $this->domains;
    }

    public function managesTransfers(): bool
    {
        return $this->managesTransfers;
    }

    /**
     * @return list<string>
     */
    public function transferAddresses(): array
    {
        if (! $this->managesTransfers) {
            throw new RuntimeException('transferAddresses called where Plesk does not manage the transfers');
        }

        return $this->acl;
    }

    /**
     * @param  list<string>  $addresses
     */
    public function allowTransfer(array $addresses): void
    {
        if (! $this->managesTransfers && $addresses !== []) {
            throw new RuntimeException('allowTransfer called where Plesk does not manage the transfers');
        }

        $this->acl = array_values(array_unique(array_merge($this->acl, $addresses)));
    }

    /**
     * @param  list<string>  $addresses
     */
    public function disallowTransfer(array $addresses): void
    {
        if (! $this->managesTransfers && $addresses !== []) {
            throw new RuntimeException('disallowTransfer called where Plesk does not manage the transfers');
        }

        $this->acl = array_values(array_diff($this->acl, $addresses));
    }
}
