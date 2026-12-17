<?php

/**
 * A subscription of the Esapanel is made only for what uses the module: for NSP, a zone that names the secondary.
 *
 * @param  array<string, mixed>  $s
 * @return list<string> the state of each subscription of the Esapanel
 */
function states(array $s): array
{
    return array_values(array_column($s['esapanel']->subscriptions, 'status'));
}

function test_without_the_secondary_among_the_ns_records_nothing_is_made(): void
{
    $s = sync_setup();
    $s['plesk']['name_servers'] = [1 => ['ns1.example.com']];
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same([0, 0, []], [$report['customers_created'], $report['subscriptions_created'], $report['errors']]);
    same([], posts($s['esapanel']), 'neither the customer');

    $s['plesk']['name_servers'] = [1 => ['ns1.example.com', 'ns2.example.net']];
    $report = $s['sync']->run($s['id'], $s['plesk']);
    same([1, 1], [$report['customers_created'], $report['subscriptions_created']]);
}

function test_without_the_record_any_more_the_subscription_is_suspended_after_a_day_and_comes_back_with_it(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk'], 1000);
    $subscriptionId = array_keys($s['esapanel']->subscriptions)[0];
    $s['store']->set('nsp.' . $s['id'], ['active' => true, 'sent' => [$subscriptionId => ['hash' => 'x', 'at' => 1000, 'zones' => 1]]]);
    $named = $s['plesk']['name_servers'];
    $s['plesk']['name_servers'] = [];

    $s['sync']->run($s['id'], $s['plesk'], 2000);
    $s['sync']->run($s['id'], $s['plesk'], 1999 + Modules_Esapanel_Nsp::LEAVE_AFTER);
    same(['active'], states($s), 'still within the day');

    $s['sync']->run($s['id'], $s['plesk'], 2000 + Modules_Esapanel_Nsp::LEAVE_AFTER);
    same(['suspended'], states($s));
    same([], $s['esapanel']->zones[$subscriptionId]['zones'], 'its zones left before the suspension');

    $s['plesk']['name_servers'] = $named;
    $report = $s['sync']->run($s['id'], $s['plesk'], 3000 + Modules_Esapanel_Nsp::LEAVE_AFTER);
    same([0, 1], [$report['subscriptions_created'], $report['reactivated']]);
    same(['active'], states($s));
}

function test_a_record_back_within_the_day_starts_the_day_again(): void
{
    $s = sync_setup();
    $named = $s['plesk']['name_servers'];
    $s['sync']->run($s['id'], $s['plesk'], 1000);

    foreach ([[2000, []], [3000, $named], [4000, []], [2000 + Modules_Esapanel_Nsp::LEAVE_AFTER, []]] as [$now, $nameServers]) {
        $s['plesk']['name_servers'] = $nameServers;
        $s['sync']->run($s['id'], $s['plesk'], $now);
    }

    same(['active'], states($s));
}

function test_when_the_name_of_the_secondary_is_not_known_nothing_is_made_nor_suspended(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk'], 1000);
    $s['esapanel']->old = true;
    $s['plesk']['subscriptions'][3] = ['id' => 3, 'name' => 'new.example', 'owner_id' => 2, 'active' => true, 'plan_guid' => 'gold'];
    $later = 1000 + 3 * Modules_Esapanel_Nsp::LEAVE_AFTER;
    $s['sync']->run($s['id'], $s['plesk'], $later);
    $report = $s['sync']->run($s['id'], $s['plesk'], 2 * $later);

    same(['active'], states($s));
    same(['NSP: This Esapanel does not tell the name of its secondary DNS: update it.'], $report['errors']);
}

function test_what_is_deleted_in_the_esapanel_is_made_again_only_when_it_is_used(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $s['esapanel']->subscriptions = [];
    $named = $s['plesk']['name_servers'];
    $s['plesk']['name_servers'] = [];
    $report = $s['sync']->run($s['id'], $s['plesk']);
    same([0, 0, []], [$report['subscriptions_created'], $report['suspended'], $report['errors']]);

    $s['esapanel']->customers = [];
    $s['plesk']['name_servers'] = $named;
    $report = $s['sync']->run($s['id'], $s['plesk']);
    same([1, 1, []], [$report['customers_created'], $report['subscriptions_created'], $report['errors']]);
}

function test_the_subscriptions_refused_for_the_same_reason_are_one_line(): void
{
    $s = sync_setup();
    $s['esapanel']->subscriptionRefusal = 'Zones: the plan of the reseller allows 1000.';

    foreach ([3, 4, 5, 6] as $id) {
        $s['plesk']['subscriptions'][$id] = ['id' => $id, 'name' => 'site' . $id . '.example', 'owner_id' => 2, 'active' => true, 'plan_guid' => 'gold'];
    }

    $report = $s['sync']->run($s['id'], $s['plesk']);
    same(1, count($report['errors']));
    same(0, strpos($report['errors'][0], 'rossi.example, site3.example, site4.example and 2 more: not created. '));
    same(true, strpos($report['errors'][0], 'allow overselling') !== false);
}

function test_a_plan_shared_with_another_module_stays_one_subscription_when_nsp_is_no_longer_used(): void
{
    $s = modules_setup();
    $s['store']->set('links.' . $s['id'], ['nsp' => ['gold' => 20], 'wfp' => ['gold' => 20]]);
    $s['sync']->run($s['id'], $s['plesk'], 1000);
    $s['plesk']['name_servers'] = [];
    $s['sync']->run($s['id'], $s['plesk'], 2000);
    $s['sync']->run($s['id'], $s['plesk'], 2000 + Modules_Esapanel_Nsp::LEAVE_AFTER);

    same([[20, 'active']], plans_and_states($s), 'the other module still uses it');
    same([], (new Modules_Esapanel_Nsp($s['store'], new Modules_Esapanel_Connections($s['store'], $s['esapanel'])))->subscriptions($s['id']));
}

function test_a_subscription_disabled_in_the_esapanel_stays_as_its_administrator_left_it(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $subscriptionId = array_keys($s['esapanel']->subscriptions)[0];
    $s['esapanel']->subscriptions[$subscriptionId]['status'] = 'disabled';

    foreach ([false, true] as $active) {
        $s['plesk']['subscriptions'][1]['active'] = $active;
        $s['sync']->run($s['id'], $s['plesk']);
        same(['disabled'], states($s));
    }
}

function test_a_suspension_of_the_administrator_of_the_esapanel_survives_the_module_not_used_and_used_again(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk'], 1000);
    $subscriptionId = array_keys($s['esapanel']->subscriptions)[0];
    $s['esapanel']->subscriptions[$subscriptionId]['status'] = 'suspended';
    $named = $s['plesk']['name_servers'];

    foreach ([[2000, []], [2000 + Modules_Esapanel_Nsp::LEAVE_AFTER, []], [3000 + Modules_Esapanel_Nsp::LEAVE_AFTER, $named]] as [$now, $nameServers]) {
        $s['plesk']['name_servers'] = $nameServers;
        $s['sync']->run($s['id'], $s['plesk'], $now);
    }

    same(['suspended'], states($s));
}

function test_a_subscription_disabled_after_the_extension_suspended_it_is_not_resumed(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $subscriptionId = array_keys($s['esapanel']->subscriptions)[0];
    $s['plesk']['subscriptions'][1]['active'] = false;
    $s['sync']->run($s['id'], $s['plesk']);
    $s['esapanel']->subscriptions[$subscriptionId]['status'] = 'disabled';
    $s['plesk']['subscriptions'][1]['active'] = true;

    same(0, $s['sync']->run($s['id'], $s['plesk'])['reactivated']);
    same(['disabled'], states($s));
}

function test_a_list_without_some_subscriptions_forgets_none_of_them(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk'], 1000);
    $s['esapanel']->listIncomplete = true;
    $s['plesk']['name_servers'] = [];
    $s['sync']->run($s['id'], $s['plesk'], 2000);
    $s['sync']->run($s['id'], $s['plesk'], 2000 + Modules_Esapanel_Nsp::LEAVE_AFTER);

    same(['suspended'], states($s), 'still followed');
}

function test_a_state_missing_from_the_list_is_read_before_anything_is_changed(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $subscriptionId = array_keys($s['esapanel']->subscriptions)[0];
    $s['plesk']['subscriptions'][1]['active'] = false;
    $s['sync']->run($s['id'], $s['plesk']);
    $s['esapanel']->subscriptions[$subscriptionId]['status'] = 'disabled';
    $s['esapanel']->listIncomplete = true;

    foreach ([true, false, true] as $active) {
        $s['plesk']['subscriptions'][1]['active'] = $active;
        $s['sync']->run($s['id'], $s['plesk']);
        same(['disabled'], states($s));
    }
}

function test_a_subscription_that_cannot_be_read_is_left_alone_and_does_not_stop_the_others(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $s['esapanel']->listIncomplete = true;
    $s['esapanel']->subscriptionForbidden = true;
    $s['plesk']['subscriptions'][1]['active'] = false;
    $s['plesk']['subscriptions'][3] = ['id' => 3, 'name' => 'new.example', 'owner_id' => 2, 'active' => true, 'plan_guid' => 'gold'];
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same(['active', 'active'], states($s));
    same([1, 1], [$report['subscriptions_created'], count($report['errors'])]);
    same(0, strpos($report['errors'][0], 'rossi.example: '));
}

function test_when_plesk_does_not_give_its_zones_only_nsp_stands_still(): void
{
    $s = modules_setup();
    $s['sync']->run($s['id'], $s['plesk'], 1000);
    unset($s['plesk']['name_servers']);
    $s['plesk']['name_servers_error'] = 'Plesk refused a request of its API: records';
    $s['plesk']['subscriptions'][3] = ['id' => 3, 'name' => 'new.example', 'owner_id' => 2, 'active' => true, 'plan_guid' => 'gold'];
    $report = $s['sync']->run($s['id'], $s['plesk'], 1000 + 2 * Modules_Esapanel_Nsp::LEAVE_AFTER);

    same([[6, 'active'], [9, 'active'], [9, 'active']], plans_and_states($s), 'only the other module is made');
    same(['NSP: Plesk refused a request of its API: records'], $report['errors']);
}

function test_nsp_switched_on_again_gives_the_whole_day_again(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk'], 1000);
    $s['plesk']['name_servers'] = [];
    $s['sync']->run($s['id'], $s['plesk'], 2000);
    $s['store']->set('nsp.' . $s['id'], ['active' => false]);
    $s['sync']->run($s['id'], $s['plesk'], 3000);
    $s['store']->set('nsp.' . $s['id'], ['active' => true]);
    $s['sync']->run($s['id'], $s['plesk'], 5000 + Modules_Esapanel_Nsp::LEAVE_AFTER);

    same(['active'], states($s));
}
