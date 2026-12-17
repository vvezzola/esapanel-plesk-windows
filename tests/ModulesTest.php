<?php

/**
 * The setup of SyncTest with two modules on: the plan "gold" of Plesk linked to the plan 6 for NSP and to the plan 9 for
 * WFP; the plan 20 of the Esapanel has both modules.
 *
 * @return array<string, mixed>
 */
function modules_setup(): array
{
    $s = sync_setup();
    $s['store']->set('plans.' . $s['id'], [6 => ['nsp.dns'], 8 => ['nsp.dns'], 9 => ['wfp.storage'], 20 => ['nsp.dns', 'wfp.storage']]);
    $s['store']->set('modules.' . $s['id'], ['wfp' => ['active' => true]]);
    $s['store']->set('links.' . $s['id'], ['nsp' => ['gold' => 6], 'wfp' => ['gold' => 9]]);

    return $s;
}

/**
 * @param  array<string, mixed>  $s
 * @return list<array{0: int, 1: string}> the plan and the status of every subscription of the Esapanel
 */
function plans_and_states(array $s): array
{
    return array_values(array_map(fn (array $subscription) => [$subscription['service_plan']['id'], $subscription['status']], $s['esapanel']->subscriptions));
}

function test_each_module_has_its_subscription_under_the_same_customer(): void
{
    $s = modules_setup();
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same([1, 2, []], [$report['customers_created'], $report['subscriptions_created'], $report['errors']]);
    same([[6, 'active'], [9, 'active']], plans_and_states($s));
    same(['plesk:srv:subscription:1:nsp', 'plesk:srv:subscription:1:wfp'], array_column($s['esapanel']->subscriptions, 'external_ref'));
    same(0, $s['sync']->run($s['id'], $s['plesk'])['subscriptions_created'], 'once');
}

function test_the_same_plan_for_two_modules_is_one_subscription(): void
{
    $s = modules_setup();
    $s['store']->set('links.' . $s['id'], ['nsp' => ['gold' => 20], 'wfp' => ['gold' => 20]]);
    $s['sync']->run($s['id'], $s['plesk']);
    same([[20, 'active']], plans_and_states($s));

    $s['store']->set('links.' . $s['id'], ['nsp' => ['gold' => 6], 'wfp' => ['gold' => 9]]);
    $s['sync']->run($s['id'], $s['plesk']);
    same([[6, 'active'], [9, 'active']], plans_and_states($s), 'split: the first one changes plan');

    $s['store']->set('links.' . $s['id'], ['nsp' => ['gold' => 20], 'wfp' => ['gold' => 20]]);
    $s['sync']->run($s['id'], $s['plesk']);
    same([[20, 'active'], [9, 'suspended']], plans_and_states($s), 'joined again');
}

function test_a_module_withdrawn_suspends_only_its_subscriptions_and_comes_back(): void
{
    $s = modules_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $s['store']->set('modules.' . $s['id'], ['wfp' => ['active' => false, 'withdrawn' => true]]);
    $s['sync']->run($s['id'], $s['plesk']);
    same([[6, 'active'], [9, 'suspended']], plans_and_states($s));

    $s['store']->set('modules.' . $s['id'], ['wfp' => ['active' => true]]);
    $s['sync']->run($s['id'], $s['plesk']);
    same([[6, 'active'], [9, 'active']], plans_and_states($s));
}

function test_a_module_switched_off_leaving_everything_creates_nothing_but_follows_the_suspensions(): void
{
    $s = modules_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $s['store']->set('modules.' . $s['id'], ['wfp' => ['active' => false]]);
    $s['plesk']['subscriptions'][7] = ['id' => 7, 'name' => 'new.example', 'owner_id' => 2, 'active' => true, 'plan_guid' => 'gold'];
    $s['plesk']['subscriptions'][1]['active'] = false;
    $s['sync']->run($s['id'], $s['plesk']);

    same([[6, 'suspended'], [9, 'suspended'], [6, 'active']], plans_and_states($s));
}

function test_the_links_and_subscriptions_of_before_the_modules_are_kept(): void
{
    $s = modules_setup();
    $s['store']->set('modules.' . $s['id'], null);
    $s['store']->set('links.' . $s['id'], ['gold' => 6]);
    $s['store']->set('map.' . $s['id'], ['customers' => [2 => 50], 'customer_info' => [2 => ['name' => 'Rossi Srl', 'email' => 'rossi@example.org']], 'subscriptions' => [
        1 => ['id' => 60, 'plan' => 6, 'label' => 'rossi.example', 'suspended_by_us' => false, 'gone' => false],
    ]]);
    $s['esapanel']->subscriptions[60] = ['id' => 60, 'status' => 'active', 'customer_id' => 50, 'label' => 'rossi.example', 'external_ref' => 'plesk:srv:subscription:1', 'service_plan' => ['id' => 6]];

    foreach ([false, true] as $active) {
        // Also while NSP was not active yet: what there was is neither suspended nor doubled.
        $s['store']->set('nsp.' . $s['id'], ['active' => $active]);
        $report = $s['sync']->run($s['id'], $s['plesk']);
        same([0, 0, 0, []], [$report['subscriptions_created'], $report['suspended'], $report['updated'], $report['errors']]);
    }

    same([60], array_keys($s['esapanel']->subscriptions));
    same([1 => ['id' => 60, 'label' => 'rossi.example', 'suspended' => false]], (new Modules_Esapanel_Nsp($s['store'], new Modules_Esapanel_Connections($s['store'], $s['esapanel'])))->subscriptions($s['id']));

    // The correspondence lost: the subscription without the module in its reference is found again.
    $s['store']->set('map.' . $s['id'], ['customers' => [2 => 50], 'customer_info' => [2 => ['name' => 'Rossi Srl', 'email' => 'rossi@example.org']]]);
    same(0, $s['sync']->run($s['id'], $s['plesk'])['subscriptions_created']);
}

function test_the_secondary_dns_uses_the_subscription_of_its_module(): void
{
    $s = modules_setup();
    $s['store']->set('links.' . $s['id'], ['wfp' => ['gold' => 20]]);
    $s['sync']->run($s['id'], $s['plesk']);
    $nsp = new Modules_Esapanel_Nsp($s['store'], new Modules_Esapanel_Connections($s['store'], $s['esapanel']));
    same([], $nsp->subscriptions($s['id']), 'a plan with NSP linked only for another module');

    (new Modules_Esapanel_Modules($s['store']))->link($s['id'], 'nsp', ['gold' => 20]);
    $s['sync']->run($s['id'], $s['plesk']);
    same(1, count($nsp->subscriptions($s['id'])));
    same(1, count($s['esapanel']->subscriptions));
}

function test_a_plan_is_offered_only_for_the_modules_it_has(): void
{
    $plan = ['id' => 6, 'type' => 'client', 'services' => [['code' => 'nsp.dns']]];

    same(true, Modules_Esapanel_Modules::offers($plan, 'nsp'));
    same(false, Modules_Esapanel_Modules::offers($plan, 'wfp'));
    same(false, Modules_Esapanel_Modules::offers(['type' => 'client_addon'] + $plan, 'nsp'));
}
