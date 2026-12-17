<?php

/**
 * The scheduled work, one run at a time: every 5 minutes, and with the button Synchronize now, the synchronization of the
 * customers and subscriptions, then the lists of NSP, so that a subscription just made gets its zones at once.
 */
class Modules_Esapanel_Runner
{
    /**
     * Synchronize every connection. Null when another run is in progress.
     *
     * @return array<string, array<string, mixed>>|null by connection, the report or the error
     */
    public static function runAll(): ?array
    {
        $lock = @fopen(pm_Context::getVarDir() . 'sync.lock', 'c');
        $store = new Modules_Esapanel_Store();
        $connections = new Modules_Esapanel_Connections($store);
        $results = [];

        if ($lock === false) {
            // Never silent: the page shows that the synchronization did not run.
            foreach (array_keys($connections->all()) as $id) {
                $results[$id] = ['at' => gmdate('c'), 'failed' => 'The extension cannot open its file ' . pm_Context::getVarDir() . 'sync.lock: check that it belongs to psaadm.'];
                $store->set('report.' . $id, $results[$id]);
            }

            return $results;
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }

        try {
            $sync = new Modules_Esapanel_Sync($store, $connections);

            if ($connections->all() === []) {
                return [];
            }

            try {
                $reader = new Modules_Esapanel_Plesk();
                $plesk = $reader->snapshot();

                foreach (array_keys($connections->all()) as $id) {
                    if ($store->get('nsp.' . $id, [])['active'] ?? false) {
                        // Only then: it reads every zone of Plesk.
                        try {
                            $plesk['name_servers'] = $reader->nameServersBySubscription();
                        } catch (Modules_Esapanel_Exception $exception) {
                            $plesk['name_servers_error'] = $exception->getMessage();
                        }

                        break;
                    }
                }
            } catch (Modules_Esapanel_Exception $exception) {
                foreach (array_keys($connections->all()) as $id) {
                    $results[$id] = ['at' => gmdate('c'), 'failed' => $exception->getMessage()];
                    $store->set('report.' . $id, $results[$id]);
                }

                return $results;
            }

            foreach (array_keys($connections->all()) as $id) {
                $results[$id] = self::syncConnection($store, $connections, $sync, $id, $plesk);
            }

            return $results;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Synchronize one connection, then read the plans of its Esapanel. The plans apart: when they cannot be read, the
     * synchronization done stays in the report with the error, and the plans read last time stay.
     *
     * @param  array<string, mixed>  $plesk  the snapshot of Plesk
     * @return array<string, mixed> the report, or the error
     */
    public static function syncConnection(Modules_Esapanel_Store $store, Modules_Esapanel_Connections $connections, Modules_Esapanel_Sync $sync, string $id, array $plesk): array
    {
        try {
            $report = $sync->run($id, $plesk);
        } catch (Modules_Esapanel_Exception $exception) {
            $report = ['at' => gmdate('c'), 'failed' => $exception->getMessage()];
            $store->set('report.' . $id, $report);

            return $report;
        }

        try {
            self::rememberPlans($store, $id, $connections->client($id)->call('GET', 'plans'));
        } catch (Modules_Esapanel_Exception $exception) {
            $report['errors'][] = 'Plans: ' . $exception->getMessage();
            $store->set('report.' . $id, $report);
        }

        return $report;
    }

    /**
     * The services of the plans of an Esapanel, to know which subscriptions have NSP.
     *
     * @param  list<array<string, mixed>>  $plans
     */
    public static function rememberPlans(Modules_Esapanel_Store $store, string $id, array $plans): void
    {
        $services = [];

        foreach ($plans as $plan) {
            $services[(int) $plan['id']] = array_values(array_map(function (array $service) {
                return (string) $service['code'];
            }, (array) ($plan['services'] ?? [])));
        }

        $store->set('plans.' . $id, $services);
    }

    /**
     * Change the state of NSP while no run is sending: the run keeps the state it read, so without the lock it would
     * write back what the administrator just changed. Waits for a run in progress.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws Modules_Esapanel_Exception when the file of the lock cannot be opened
     */
    public static function withNspLock(callable $change)
    {
        $lock = @fopen(self::nspLockFile(), 'c');

        if ($lock === false) {
            throw new Modules_Esapanel_Exception('The extension cannot open its file ' . self::nspLockFile() . ': check that it belongs to psaadm.');
        }

        flock($lock, LOCK_EX);

        try {
            return $change();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Send the lists of NSP of every connection where it is active.
     *
     * @param  bool  $wait  wait for a run in progress (the page), instead of leaving the work to it (the scheduled task)
     */
    public static function runNsp(bool $wait = false): void
    {
        $lock = @fopen(self::nspLockFile(), 'c');
        $store = new Modules_Esapanel_Store();
        $connections = new Modules_Esapanel_Connections($store);
        $nsp = new Modules_Esapanel_Nsp($store, $connections);

        if ($lock === false) {
            // Never silent: the page shows that nothing was sent.
            foreach (array_keys($connections->all()) as $id) {
                $state = $nsp->state($id);
                $state['report'] = ['at' => gmdate('c'), 'sent' => 0, 'errors' => ['The extension cannot open its file ' . self::nspLockFile() . ': check that it belongs to psaadm.'], 'failed' => true];
                $store->set('nsp.' . $id, $state);
            }

            return;
        }

        if (! flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return;
        }

        try {
            $plesk = new Modules_Esapanel_Plesk();

            foreach (array_keys($connections->all()) as $id) {
                try {
                    $nsp->run($id, $plesk);
                } catch (Modules_Esapanel_Exception $exception) {
                    $state = $nsp->state($id);
                    $state['report'] = ['at' => gmdate('c'), 'sent' => 0, 'errors' => [$exception->getMessage()], 'failed' => true];
                    $store->set('nsp.' . $id, $state);
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function nspLockFile(): string
    {
        return pm_Context::getVarDir() . 'nsp.lock';
    }
}
