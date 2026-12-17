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

    /** @var bool true: like Plesk on Windows, the transfer addresses are the AXFR records of each zone */
    public $byZone = false;

    /** @var array<string, array<string, int>> the AXFR records, by key of the domain that holds them and address */
    public $records = [];

    /** @var int */
    private $nextRecord = 500;

    /** @var list<string> the keys of the domains whose records cannot be changed */
    public $recordsRefused = [];

    /** @var bool */
    public $broken = false;

    /** @var bool the records cannot be read */
    public $recordsBroken = false;

    /**
     * @param  list<string>  $ns  the name servers in its NS records
     */
    public function alias(string $name, string $of): void
    {
        $parent = $this->domains[$of];
        $this->domains[$name] = ['key' => 'alias:' . (count($this->domains) + 1), 'name' => $name, 'webspace_id' => $parent['webspace_id'], 'address' => $parent['address'], 'parent' => $parent['key'], 'parent_name' => $of];
        $this->ns[$name] = $this->ns[$of];
        ksort($this->domains);
    }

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

    public function transfersByZone(): bool
    {
        return $this->byZone;
    }

    /**
     * @param  array<string, array<string, mixed>>  $domains
     * @return array<string, array<string, int>>
     */
    public function transferRecords(array $domains): array
    {
        if (! $this->byZone) {
            throw new RuntimeException('transferRecords called where the transfers are not by zone');
        }

        return $this->records;
    }

    public function addTransferRecord(string $source, string $address): int
    {
        if (in_array($source, $this->recordsRefused, true)) {
            throw Modules_Esapanel_Exception::plesk('Plesk refused a request of its API: add_rec');
        }

        $this->records[$source][$address] = ++$this->nextRecord;

        return $this->nextRecord;
    }

    public function removeTransferRecord(int $recordId): void
    {
        foreach ($this->records as $source => $records) {
            foreach ($records as $address => $id) {
                if ($id === $recordId) {
                    unset($this->records[$source][$address]);
                }
            }

            if ($this->records[$source] === []) {
                unset($this->records[$source]);
            }
        }
    }

    /**
     * @return list<string>
     */
    public function transferAddresses(): array
    {
        if ($this->byZone) {
            throw new RuntimeException('transferAddresses called where the transfers are by zone');
        }

        return $this->acl;
    }

    /**
     * @param  list<string>  $addresses
     */
    public function allowTransfer(array $addresses): void
    {
        if ($this->byZone && $addresses !== []) {
            throw new RuntimeException('allowTransfer called where the transfers are by zone');
        }

        $this->acl = array_values(array_unique(array_merge($this->acl, $addresses)));
    }

    /**
     * @param  list<string>  $addresses
     */
    public function disallowTransfer(array $addresses): void
    {
        if ($this->byZone && $addresses !== []) {
            throw new RuntimeException('disallowTransfer called where the transfers are by zone');
        }

        $this->acl = array_values(array_diff($this->acl, $addresses));
    }
}
