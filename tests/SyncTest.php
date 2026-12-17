<?php

/**
 * A Plesk with one customer of the administrator and its subscriptions; the plan "gold" is linked to the plan 6 of the
 * Esapanel.
 *
 * @return array{store: Modules_Esapanel_Store, esapanel: FakeEsapanel, sync: Modules_Esapanel_Sync, id: string, plesk: array<string, mixed>}
 */
function sync_setup(): array
{
    $store = new Modules_Esapanel_Store([]);
    $esapanel = new FakeEsapanel();
    $connections = new Modules_Esapanel_Connections($store, $esapanel);
    $id = $connections->connect('https://panel.example.com', 'key')['id'];
    $store->set('nsp.' . $id, ['active' => true]);
    $store->set('links.' . $id, ['nsp' => ['gold' => 6]]);

    return [
        'store' => $store,
        'esapanel' => $esapanel,
        'sync' => new Modules_Esapanel_Sync($store, $connections),
        'id' => $id,
        'plesk' => [
            'server_guid' => 'srv',
            'customers' => [
                2 => ['id' => 2, 'login' => 'rossi', 'name' => 'Rossi Srl', 'email' => 'rossi@example.org', 'active' => true, 'owner' => 'admin'],
            ],
            'subscriptions' => [
                1 => ['id' => 1, 'name' => 'rossi.example', 'owner_id' => 2, 'active' => true, 'plan_guid' => 'gold'],
                2 => ['id' => 2, 'name' => 'other.example', 'owner_id' => 2, 'active' => true, 'plan_guid' => 'silver'],
            ],
            // Every subscription names the secondary, unless a test says otherwise.
            'name_servers' => array_fill(1, 9, ['ns1.example.com', 'ns2.example.net']),
        ],
    ];
}

/**
 * @param  array<string, mixed>  $esapanel
 * @return list<array<string, mixed>>
 */
function posts(FakeEsapanel $esapanel): array
{
    return array_values(array_filter($esapanel->calls, function (string $call) {
        return strpos($call, 'POST ') === 0;
    }));
}

function test_a_subscription_with_a_linked_plan_gets_its_customer_and_subscription(): void
{
    $s = sync_setup();
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same(1, $report['customers_created']);
    same(1, $report['subscriptions_created']);
    $customer = array_values($s['esapanel']->customers)[0];
    same('plesk:srv:customer:2', $customer['external_ref']);
    same('Rossi Srl', $customer['name']);
    same('password', $customer['password_mode'], 'no invitation while the access of the customers is off');
    $subscription = array_values($s['esapanel']->subscriptions)[0];
    same(['plesk:srv:subscription:1:nsp', 'rossi.example', 6, $customer['id']], [$subscription['external_ref'], $subscription['label'], $subscription['service_plan']['id'], $subscription['customer_id']]);
}

function test_a_plan_not_linked_brings_nothing(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk']);

    same(1, count($s['esapanel']->subscriptions), 'only the subscription of the linked plan');
}

function test_a_reseller_of_plesk_and_its_customer_are_two_customers_each_with_its_subscription(): void
{
    $s = sync_setup();
    $s['plesk']['customers'] = [
        3 => ['id' => 3, 'login' => 'verdi', 'name' => 'Verdi', 'email' => 'verdi@example.org', 'active' => true, 'owner' => 'hosting'],
        4 => ['id' => 4, 'login' => 'hosting', 'name' => 'Hosting Srl', 'email' => 'hosting@example.org', 'active' => true, 'owner' => 'admin'],
    ];
    $s['plesk']['subscriptions'] = [
        3 => ['id' => 3, 'name' => 'verdi.example', 'owner_id' => 3, 'active' => true, 'plan_guid' => 'gold'],
        4 => ['id' => 4, 'name' => 'hosting.example', 'owner_id' => 4, 'active' => true, 'plan_guid' => 'gold'],
    ];
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same([], $report['errors']);
    $names = array_map(fn (array $customer) => $customer['name'], $s['esapanel']->customers);
    same(['verdi.example' => 'Verdi', 'hosting.example' => 'Hosting Srl'], array_combine(
        array_column($s['esapanel']->subscriptions, 'label'),
        array_map(fn (array $subscription) => $names[$subscription['customer_id']], array_values($s['esapanel']->subscriptions))
    ));
}

function test_with_the_access_of_the_customers_on_the_owner_is_invited(): void
{
    $s = sync_setup();
    $s['store']->set('settings', ['customer_access' => true]);
    $s['sync']->run($s['id'], $s['plesk']);

    $customer = array_values($s['esapanel']->customers)[0];
    same('link', $customer['password_mode']);
    same(false, isset($customer['password']));
}

function test_the_subscriptions_of_the_administrator_of_plesk_are_own_subscriptions_of_the_reseller_of_the_server(): void
{
    $s = sync_setup();
    $s['plesk']['subscriptions'] = [
        5 => ['id' => 5, 'name' => 'server.example', 'owner_id' => 1, 'active' => true, 'plan_guid' => 'gold'],
        6 => ['id' => 6, 'name' => 'other.example', 'owner_id' => 0, 'active' => true, 'plan_guid' => 'gold'],
    ];
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same([], $report['errors']);
    same(0, $report['customers_created'], 'no customer for the administrator');
    same(2, $report['subscriptions_created'], 'also those without an owner in the answer of Plesk');
    same([7, 7], array_values(array_map(fn (array $subscription) => $subscription['customer_id'], $s['esapanel']->subscriptions)));
}

function test_running_again_creates_nothing_more(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $before = count(posts($s['esapanel']));
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same($before, count(posts($s['esapanel'])));
    same([0, 0, 0], [$report['customers_created'], $report['subscriptions_created'], $report['updated']]);
}

function test_a_lost_correspondence_finds_the_objects_again_instead_of_doubling_them(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $s['store']->set('map.' . $s['id'], null);
    $s['sync']->run($s['id'], $s['plesk']);

    same(1, count($s['esapanel']->customers));
    same(1, count($s['esapanel']->subscriptions));
}

function test_a_customer_with_the_email_of_one_already_in_the_esapanel_waits_for_the_choice(): void
{
    $s = sync_setup();
    $s['esapanel']->customers[50] = ['id' => 50, 'name' => 'Rossi', 'email' => 'ROSSI@example.org', 'owner_email' => 'old@example.org', 'external_ref' => null, 'status' => 'active'];
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same(1, $report['pending']);
    same([], $s['esapanel']->subscriptions, 'nothing created while waiting');
    same([2 => ['candidate' => 50, 'candidate_name' => 'Rossi', 'name' => 'Rossi Srl', 'email' => 'rossi@example.org']], $s['sync']->pending($s['id']));

    $s['sync']->decide($s['id'], 2, 50);
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same(0, $report['pending']);
    same(0, $report['customers_created']);
    same('plesk:srv:customer:2', $s['esapanel']->customers[50]['external_ref'], 'the linked customer carries the reference');
    same(50, array_values($s['esapanel']->subscriptions)[0]['customer_id']);
}

function test_two_customers_of_plesk_with_the_same_email_are_never_offered_as_one(): void
{
    $s = sync_setup();
    $s['plesk']['customers'][4] = ['id' => 4, 'login' => 'hosting', 'name' => 'Hosting Srl', 'email' => 'rossi@example.org', 'active' => true, 'owner' => 'admin'];
    $s['plesk']['subscriptions'][4] = ['id' => 4, 'name' => 'hosting.example', 'owner_id' => 4, 'active' => true, 'plan_guid' => 'gold'];
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same([], $s['sync']->pending($s['id']));
    same(['hosting.example: The Esapanel answered 422: The owner email has already been taken.'], $report['errors'], 'told, not mixed');
    same(1, count($s['esapanel']->customers));
}

function test_the_administrator_can_choose_a_new_customer_instead(): void
{
    $s = sync_setup();
    $s['esapanel']->customers[50] = ['id' => 50, 'name' => 'Rossi', 'email' => 'rossi@example.org', 'owner_email' => 'old@example.org', 'external_ref' => null, 'status' => 'active'];
    $s['sync']->run($s['id'], $s['plesk']);
    $s['sync']->decide($s['id'], 2, 'new');
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same(1, $report['customers_created']);
    same(2, count($s['esapanel']->customers));
}

function test_suspension_follows_plesk_both_ways(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $subscriptionId = array_keys($s['esapanel']->subscriptions)[0];

    $s['plesk']['subscriptions'][1]['active'] = false;
    same(1, $s['sync']->run($s['id'], $s['plesk'])['suspended']);
    same('suspended', $s['esapanel']->subscriptions[$subscriptionId]['status']);
    same(0, $s['sync']->run($s['id'], $s['plesk'])['suspended'], 'once');

    $s['plesk']['subscriptions'][1]['active'] = true;
    same(1, $s['sync']->run($s['id'], $s['plesk'])['reactivated']);
    same('active', $s['esapanel']->subscriptions[$subscriptionId]['status']);
}

function test_a_subscription_suspended_in_the_esapanel_by_its_administrator_is_not_reactivated(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $subscriptionId = array_keys($s['esapanel']->subscriptions)[0];
    $s['esapanel']->subscriptions[$subscriptionId]['status'] = 'suspended';

    same(0, $s['sync']->run($s['id'], $s['plesk'])['reactivated']);
    same('suspended', $s['esapanel']->subscriptions[$subscriptionId]['status']);
}

function test_a_subscription_removed_from_plesk_is_only_suspended(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $subscriptionId = array_keys($s['esapanel']->subscriptions)[0];
    unset($s['plesk']['subscriptions'][1]);

    same(1, $s['sync']->run($s['id'], $s['plesk'])['suspended']);
    same('suspended', $s['esapanel']->subscriptions[$subscriptionId]['status']);
    same(0, $s['sync']->run($s['id'], $s['plesk'])['suspended'], 'once');
    same(false, in_array('DELETE subscriptions/' . $subscriptionId, $s['esapanel']->calls, true), 'never deleted');
}

function test_a_change_of_plan_follows_and_a_plan_no_longer_linked_suspends(): void
{
    $s = sync_setup();
    $s['store']->set('links.' . $s['id'], ['nsp' => ['gold' => 6, 'platinum' => 8]]);
    $s['sync']->run($s['id'], $s['plesk']);
    $subscriptionId = array_keys($s['esapanel']->subscriptions)[0];

    $s['plesk']['subscriptions'][1]['plan_guid'] = 'platinum';
    $s['sync']->run($s['id'], $s['plesk']);
    same(8, $s['esapanel']->subscriptions[$subscriptionId]['service_plan']['id']);

    $s['plesk']['subscriptions'][1]['plan_guid'] = 'silver';
    same(1, $s['sync']->run($s['id'], $s['plesk'])['suspended']);

    $s['plesk']['subscriptions'][1]['plan_guid'] = 'gold';
    $report = $s['sync']->run($s['id'], $s['plesk']);
    same([0, 1], [$report['subscriptions_created'], $report['reactivated']], 'linked again: the same subscription comes back');
    same(6, $s['esapanel']->subscriptions[$subscriptionId]['service_plan']['id']);
}

function test_names_changed_in_plesk_change_in_the_esapanel(): void
{
    $s = sync_setup();
    $s['sync']->run($s['id'], $s['plesk']);
    $subscriptionId = array_keys($s['esapanel']->subscriptions)[0];
    $customerId = array_keys($s['esapanel']->customers)[0];

    $s['plesk']['subscriptions'][1]['name'] = 'rossi-new.example';
    $s['plesk']['customers'][2]['name'] = 'Rossi Spa';
    $s['sync']->run($s['id'], $s['plesk']);

    same('rossi-new.example', $s['esapanel']->subscriptions[$subscriptionId]['label']);
    same('Rossi Spa', $s['esapanel']->customers[$customerId]['name']);
    same('active', $s['esapanel']->customers[$customerId]['status'], 'the rest of the customer kept');
}

function test_a_refusal_for_one_subscription_does_not_stop_the_others(): void
{
    $s = sync_setup();
    $s['esapanel']->customers[60] = ['id' => 60, 'name' => 'Other', 'email' => 'other@example.org', 'owner_email' => 'rossi@example.org', 'external_ref' => null, 'status' => 'active'];
    $s['plesk']['customers'][4] = ['id' => 4, 'login' => 'bianchi', 'name' => 'Bianchi', 'email' => 'bianchi@example.org', 'active' => true, 'owner' => 'admin'];
    $s['plesk']['subscriptions'][4] = ['id' => 4, 'name' => 'bianchi.example', 'owner_id' => 4, 'active' => true, 'plan_guid' => 'gold'];
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same(1, count($report['errors']));
    same(0, strpos($report['errors'][0], 'rossi.example: '), 'the error names the subscription');
    same(1, $report['subscriptions_created'], 'bianchi.example created anyway');
}

function test_a_creation_refused_succeeds_at_the_next_run_once_its_cause_is_removed(): void
{
    $s = sync_setup();
    $s['esapanel']->refusal = 'The reseller has no reseller plan.';
    same(['rossi.example: The Esapanel answered 422: The reseller has no reseller plan.'], $s['sync']->run($s['id'], $s['plesk'])['errors']);

    $s['esapanel']->refusal = null;
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same([1, 1, []], [$report['customers_created'], $report['subscriptions_created'], $report['errors']]);
}

function test_a_connection_made_with_an_account_of_the_administrator_is_not_synchronized(): void
{
    $s = sync_setup();
    $connections = $s['store']->get('connections');
    unset($connections[$s['id']]['tier']);
    $s['store']->set('connections', $connections);

    fails(function () use ($s) {
        $s['sync']->run($s['id'], $s['plesk']);
    }, 'connect it again with the account of the reseller');
    same([], posts($s['esapanel']));

    $s['store']->set('nsp.' . $s['id'], ['active' => true]);
    fails(function () use ($s) {
        (new Modules_Esapanel_Nsp($s['store'], new Modules_Esapanel_Connections($s['store'], $s['esapanel'])))->run($s['id'], new FakePlesk());
    }, 'connect it again with the account of the reseller');
}

function test_an_esapanel_that_does_not_answer_stops_the_run(): void
{
    $s = sync_setup();
    $s['esapanel']->down = 0;

    fails(function () use ($s) {
        $s['sync']->run($s['id'], $s['plesk']);
    }, 'does not answer');
}


function test_a_customer_of_plesk_without_email_stops_only_its_subscription(): void
{
    $s = sync_setup();
    $s['plesk']['customers'][2]['email'] = '';
    $s['plesk']['customers'][4] = ['id' => 4, 'login' => 'bianchi', 'name' => 'Bianchi', 'email' => 'bianchi@example.org', 'active' => true, 'owner' => 'admin'];
    $s['plesk']['subscriptions'][4] = ['id' => 4, 'name' => 'bianchi.example', 'owner_id' => 4, 'active' => true, 'plan_guid' => 'gold'];
    $report = $s['sync']->run($s['id'], $s['plesk']);

    same(['rossi.example: its customer rossi has no email in Plesk.'], $report['errors']);
    same(1, $report['subscriptions_created'], 'bianchi.example created anyway');
}

function test_a_failure_reading_the_plans_keeps_the_synchronization_and_the_plans_read_before(): void
{
    $s = sync_setup();
    $connections = new Modules_Esapanel_Connections($s['store'], $s['esapanel']);
    $s['store']->set('plans.' . $s['id'], [6 => ['nsp.dns']]);
    $s['esapanel']->plansDown = 500;
    $report = Modules_Esapanel_Runner::syncConnection($s['store'], $connections, $s['sync'], $s['id'], $s['plesk']);

    same(false, isset($report['failed']));
    same(1, $report['subscriptions_created']);
    same(1, count(array_filter($report['errors'], function (string $error) {
        return strpos($error, 'Plans: ') === 0;
    })));
    same($report, $s['store']->get('report.' . $s['id']));
    same([6 => ['nsp.dns']], $s['store']->get('plans.' . $s['id']));
}
