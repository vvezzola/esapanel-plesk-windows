<?php

/**
 * The modules of an Esapanel used from Plesk, each with its own correspondence of the plans: the plans of the Esapanel
 * belong to its modules, so a service plan of Plesk is linked to one plan for each module switched on.
 *
 * - links: for each module, the plan of the Esapanel of each service plan of Plesk;
 * - map: the correspondence of the customers and, for each subscription of Plesk, its subscriptions of the Esapanel: one
 *   for each plan chosen, kept under the first of the modules it serves. The same plan chosen for two modules is one
 *   subscription.
 *
 * Before the 0.5.0 a service plan had one link and a subscription of Plesk one subscription: they are read as those of
 * the modules of that plan.
 */
class Modules_Esapanel_Modules
{
    /**
     * The modules the extension can use. The others are shown as not available yet.
     */
    public const SUPPORTED = ['nsp'];

    /** @var Modules_Esapanel_Store */
    private $store;

    public function __construct(Modules_Esapanel_Store $store)
    {
        $this->store = $store;
    }

    /**
     * What the synchronization does with the subscriptions of a module:
     *
     * - on: they follow the plans linked;
     * - left: switched off leaving what there is, or never switched on: those already there follow the suspensions of
     *   Plesk, no new ones;
     * - off: switched off withdrawing everything: they are suspended.
     */
    public function mode(string $id, string $module): string
    {
        $state = $module === 'nsp' ? (array) $this->store->get('nsp.' . $id, []) : (array) ($this->store->get('modules.' . $id, [])[$module] ?? []);

        if (! empty($state['active'])) {
            return 'on';
        }

        return empty($state['withdrawn']) ? 'left' : 'off';
    }

    /**
     * @return array<string, array<string, int>> by module, by guid of the service plan of Plesk, the plan of the Esapanel
     */
    public function links(string $id): array
    {
        $links = [];

        foreach ((array) $this->store->get('links.' . $id, []) as $key => $value) {
            if (is_array($value)) {
                $links[(string) $key] = array_map('intval', $value);

                continue;
            }

            // Before the 0.5.0: guid => plan.
            foreach ($this->modulesOf($id, (int) $value) as $module) {
                $links[$module][(string) $key] = (int) $value;
            }
        }

        return $links;
    }

    /**
     * @param  array<string, int>  $chosen  by guid of the service plan of Plesk, the plan of the Esapanel
     */
    public function link(string $id, string $module, array $chosen): void
    {
        $links = $this->links($id);
        $links[$module] = $chosen;
        $this->store->set('links.' . $id, $links);
    }

    /**
     * The correspondence kept for a connection.
     *
     * @return array{customers: array<int, int>, customer_info: array<int, array{name: string, email: string}>, subscriptions: array<int, array<string, array{id: int, plan: int, label: string, suspended_by_us: bool, gone: bool, modules: list<string>}>>, pending: array<int, array<string, mixed>>, decisions: array<int, int|string>, unused: array<string, array<int, int>>} unused: by module, when each subscription of Plesk was first seen without using it
     */
    public function map(string $id): array
    {
        $map = (array) $this->store->get('map.' . $id, []) + ['customers' => [], 'customer_info' => [], 'subscriptions' => [], 'pending' => [], 'decisions' => [], 'unused' => []];

        foreach ($map['subscriptions'] as $pleskId => $entries) {
            // Before the 0.5.0: the subscription itself, not one for each module.
            if (isset($entries['id'])) {
                $modules = $this->modulesOf($id, (int) $entries['plan']);
                $map['subscriptions'][$pleskId] = [$modules[0] => $entries + ['modules' => $modules]];
            }
        }

        return $map;
    }

    /**
     * The modules a plan of the Esapanel serves: those the extension can use first. NSP when the plan is not known: the
     * only one before the 0.5.0.
     *
     * @return non-empty-list<string>
     */
    public function modulesOf(string $id, int $planId): array
    {
        $modules = [];

        foreach ((array) ($this->store->get('plans.' . $id, [])[$planId] ?? []) as $service) {
            $modules[] = explode('.', (string) $service)[0];
        }

        $modules = array_values(array_unique($modules));
        $supported = array_values(array_intersect(self::SUPPORTED, $modules));

        if ($supported !== []) {
            return $supported;
        }

        return $modules === [] ? ['nsp'] : [$modules[0]];
    }

    /**
     * Whether a plan of the Esapanel, as its API gives it, can be chosen for a module: a plan for customers with a
     * service of that module.
     *
     * @param  array<string, mixed>  $plan
     */
    public static function offers(array $plan, string $module): bool
    {
        if (($plan['type'] ?? '') !== 'client') {
            return false;
        }

        foreach ((array) ($plan['services'] ?? []) as $service) {
            if (strpos((string) $service['code'], $module . '.') === 0) {
                return true;
            }
        }

        return false;
    }
}
