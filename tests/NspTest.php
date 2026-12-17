<?php

/**
 * An Esapanel with two subscriptions linked to Plesk: 100 with NSP (Plesk subscription 1), 101 with CSP only (Plesk
 * subscription 2); the secondary is ns2.example.net. Plesk with two domains in the first, one naming the secondary, and
 * one in the second, naming the secondary too.
 *
 * @return array{store: Modules_Esapanel_Store, esapanel: FakeEsapanel, plesk: FakePlesk, nsp: Modules_Esapanel_Nsp, id: string}
 */
function nsp_setup(): array
{
    $store = new Modules_Esapanel_Store([]);
    $esapanel = new FakeEsapanel();
    $connections = new Modules_Esapanel_Connections($store, $esapanel);
    $id = $connections->connect('https://panel.example.com', 'key')['id'];
    $store->set('plans.' . $id, [6 => ['nsp.dns'], 3 => ['csp.syslog']]);
    $store->set('map.' . $id, ['subscriptions' => [
        1 => ['id' => 100, 'plan' => 6, 'label' => 'rossi.example', 'suspended_by_us' => false, 'gone' => false],
        2 => ['id' => 101, 'plan' => 3, 'label' => 'csp.example', 'suspended_by_us' => false, 'gone' => false],
    ]]);
    $esapanel->subscriptions[100] = ['id' => 100, 'status' => 'active', 'external_ref' => 'a', 'label' => 'rossi.example', 'customer_id' => 5, 'service_plan' => ['id' => 6]];
    $esapanel->subscriptions[101] = ['id' => 101, 'status' => 'active', 'external_ref' => 'b', 'label' => 'csp.example', 'customer_id' => 5, 'service_plan' => ['id' => 3]];
    $plesk = new FakePlesk();
    $plesk->acl = ['192.0.2.1'];
    $plesk->add('rossi.example', 1, ['ns1.example.com', 'ns2.example.net']);
    $plesk->add('shop.rossi.example', 1);
    $plesk->add('csp.example', 2, ['ns1.example.com', 'ns2.example.net']);

    return ['store' => $store, 'esapanel' => $esapanel, 'plesk' => $plesk, 'nsp' => new Modules_Esapanel_Nsp($store, $connections), 'id' => $id];
}

/**
 * @param  array<string, mixed>  $s
 * @return list<string>
 */
function zone_puts(array $s): array
{
    return array_values(array_filter($s['esapanel']->calls, function (string $call) {
        return strpos($call, 'PUT ') === 0 && substr($call, -6) === '/zones';
    }));
}

function test_nsp_does_nothing_until_it_is_activated(): void
{
    $s = nsp_setup();

    same(null, $s['nsp']->run($s['id'], $s['plesk']));
    same([], zone_puts($s));
    same(['192.0.2.1'], $s['plesk']->acl);
}

function test_activating_allows_the_transfer_and_sends_the_zones_that_name_the_secondary(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $report = $s['nsp']->run($s['id'], $s['plesk']);
    $state = $s['nsp']->state($s['id']);

    same(1, $report['sent']);
    same(['zones' => ['rossi.example'], 'addresses' => ['203.0.113.10']], $s['esapanel']->zones[100]);
    same(false, isset($s['esapanel']->zones[101]), 'a subscription without NSP gets nothing');
    same(['192.0.2.1', '198.51.100.53'], $s['plesk']->acl);
    same(['198.51.100.53'], $state['acl_added']);
    same(['rossi.example' => ['subscription' => 100, 'label' => 'rossi.example']], $state['listed']);
    same(['csp.example'], $state['without_plan'], 'named, but the plan has no NSP');
    same(['shop.rossi.example'], $state['without_ns']);
}

/**
 * @return array<string, mixed> nsp_setup() on a Plesk whose transfer addresses are those of each zone, like Windows
 */
function nsp_by_zone(): array
{
    $s = nsp_setup();
    $s['plesk']->byZone = true;
    $s['plesk']->acl = [];
    $s['plesk']->records = ['site:1' => ['192.0.2.1' => 7]];
    $s['nsp']->activate($s['id']);

    return $s;
}

function test_by_zone_the_secondary_gets_an_axfr_record_in_each_zone_it_takes_and_nothing_else_changes(): void
{
    $s = nsp_by_zone();
    $report = $s['nsp']->run($s['id'], $s['plesk']);
    $state = $s['nsp']->state($s['id']);

    same([], $report['errors']);
    same(['zones' => ['rossi.example'], 'addresses' => ['203.0.113.10']], $s['esapanel']->zones[100]);
    same(['site:1' => ['192.0.2.1' => 7, '198.51.100.53' => 501]], $s['plesk']->records, 'the record of another secondary stays');
    same(['site:1' => ['198.51.100.53' => 501]], $state['axfr_added']);
    same([], $s['plesk']->acl);
}

function test_by_zone_the_record_goes_when_the_zone_leaves_the_secondary_and_one_already_there_is_never_touched(): void
{
    $s = nsp_by_zone();
    $s['plesk']->records['site:3'] = ['198.51.100.53' => 9];
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['plesk']->ns['rossi.example'] = ['ns1.example.com'];
    $s['nsp']->run($s['id'], $s['plesk'], 2000);

    same(501, $s['plesk']->records['site:1']['198.51.100.53'] ?? null, 'still there while the zone is leaving');

    $s['nsp']->run($s['id'], $s['plesk'], 2000 + Modules_Esapanel_Nsp::LEAVE_AFTER);

    same(['site:1' => ['192.0.2.1' => 7], 'site:3' => ['198.51.100.53' => 9]], $s['plesk']->records, 'gone with the zone; the one the administrator put in csp.example stays');
    same([], $s['nsp']->state($s['id'])['axfr_added']);
}

function test_by_zone_an_alias_puts_the_record_in_its_domain(): void
{
    $s = nsp_by_zone();
    $s['plesk']->ns['rossi.example'] = ['ns1.example.com'];
    $s['plesk']->alias('rossi-alias.example', 'rossi.example');
    $s['plesk']->ns['rossi-alias.example'] = ['ns1.example.com', 'ns2.example.net'];
    $s['nsp']->run($s['id'], $s['plesk']);

    same(['rossi-alias.example'], $s['esapanel']->zones[100]['zones']);
    same(['site:1' => ['198.51.100.53' => 501]], $s['nsp']->state($s['id'])['axfr_added']);
}

function test_by_zone_a_refused_record_is_reported_and_the_lists_still_go(): void
{
    $s = nsp_by_zone();
    $s['plesk']->recordsRefused = ['site:1'];
    $report = $s['nsp']->run($s['id'], $s['plesk']);

    same(['rossi.example: Plesk refused a request of its API: add_rec'], $report['errors']);
    same(['rossi.example'], $s['esapanel']->zones[100]['zones']);
    same([], $s['nsp']->state($s['id'])['axfr_added']);
}

function test_by_zone_deactivating_removes_only_the_records_the_extension_added(): void
{
    $s = nsp_by_zone();
    $s['nsp']->run($s['id'], $s['plesk']);
    $s['nsp']->deactivate($s['id'], false, $s['plesk']);

    same(['site:1' => ['192.0.2.1' => 7]], $s['plesk']->records);
    same([], $s['nsp']->state($s['id'])['axfr_added']);
    same(false, $s['nsp']->state($s['id'])['active']);
}

function test_a_zone_goes_on_the_secondary_when_its_ns_record_is_added(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['plesk']->ns['shop.rossi.example'][] = 'ns2.example.net';
    $s['nsp']->run($s['id'], $s['plesk'], 1300);

    same(['rossi.example', 'shop.rossi.example'], $s['esapanel']->zones[100]['zones']);
    same([], $s['nsp']->state($s['id'])['without_ns']);
}

function test_the_same_list_is_sent_again_only_after_a_day(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);

    same(0, $s['nsp']->run($s['id'], $s['plesk'], 1300)['sent']);
    same(1, $s['nsp']->run($s['id'], $s['plesk'], 1000 + Modules_Esapanel_Nsp::RESEND_AFTER)['sent']);
}

function test_a_changed_address_sends_the_list_again(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['plesk']->domains['rossi.example']['address'] = '203.0.113.20';

    same(1, $s['nsp']->run($s['id'], $s['plesk'], 1300)['sent']);
    same(['203.0.113.20'], $s['esapanel']->zones[100]['addresses']);
}

function test_a_zone_whose_ns_record_went_away_leaves_after_a_day(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['plesk']->ns['rossi.example'] = ['ns1.example.com'];

    $s['nsp']->run($s['id'], $s['plesk'], 2000);
    same(1, count(zone_puts($s)), 'still on the secondary');
    same(['rossi.example' => 2000], $s['nsp']->state($s['id'])['leaving']);

    $s['nsp']->run($s['id'], $s['plesk'], 2000 + Modules_Esapanel_Nsp::LEAVE_AFTER);
    same([], $s['esapanel']->zones[100]['zones']);
    same([], $s['nsp']->state($s['id'])['leaving']);
    same(['rossi.example', 'shop.rossi.example'], $s['nsp']->state($s['id'])['without_ns']);
}

function test_a_zone_whose_ns_record_comes_back_within_the_day_stays(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['plesk']->ns['rossi.example'] = ['ns1.example.com'];
    $s['nsp']->run($s['id'], $s['plesk'], 2000);
    $s['plesk']->ns['rossi.example'] = ['ns1.example.com', 'ns2.example.net'];
    $s['nsp']->run($s['id'], $s['plesk'], 3000);
    $s['nsp']->run($s['id'], $s['plesk'], 2000 + Modules_Esapanel_Nsp::LEAVE_AFTER);

    same(['rossi.example'], $s['esapanel']->zones[100]['zones'], 'still on the secondary after the day');
    same([], $s['nsp']->state($s['id'])['leaving']);
}

function test_a_domain_deleted_in_plesk_leaves_at_once(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    unset($s['plesk']->domains['rossi.example']);
    $s['nsp']->run($s['id'], $s['plesk'], 1300);

    same([], $s['esapanel']->zones[100]['zones']);
}

function test_when_plesk_cannot_be_read_nothing_is_sent(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['plesk']->broken = true;

    fails(function () use ($s) {
        $s['nsp']->run($s['id'], $s['plesk']);
    }, 'broken');
    same([], zone_puts($s));
}

function test_the_zones_refused_by_the_esapanel_are_kept_for_the_page(): void
{
    $s = nsp_setup();
    $s['esapanel']->taken = ['rossi.example'];
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk']);

    same(['rossi.example' => 'another primary has it'], Modules_Esapanel_Nsp::refused($s['nsp']->state($s['id'])));
}

function test_a_list_with_refused_zones_is_sent_again_after_15_minutes(): void
{
    $s = nsp_setup();
    $s['esapanel']->taken = ['rossi.example'];
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['esapanel']->taken = [];

    same(0, $s['nsp']->run($s['id'], $s['plesk'], 1300)['sent']);
    same(1, $s['nsp']->run($s['id'], $s['plesk'], 1000 + Modules_Esapanel_Nsp::RETRY_REFUSED)['sent']);
    same([], Modules_Esapanel_Nsp::refused($s['nsp']->state($s['id'])));
    same(0, $s['nsp']->run($s['id'], $s['plesk'], 1000 + 2 * Modules_Esapanel_Nsp::RETRY_REFUSED)['sent'], 'accepted: once a day again');
}

function test_a_subscription_that_loses_nsp_gets_an_empty_list_once(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['store']->set('plans.' . $s['id'], [6 => ['csp.syslog'], 3 => ['csp.syslog']]);

    $s['nsp']->run($s['id'], $s['plesk'], 1300);
    same([], $s['esapanel']->zones[100]['zones'], 'at once, without waiting a day');
    same(['csp.example', 'rossi.example'], $s['nsp']->state($s['id'])['without_plan']);
    $s['nsp']->run($s['id'], $s['plesk'], 1600 + Modules_Esapanel_Nsp::RESEND_AFTER);
    same(2, count(zone_puts($s)), 'not again');
}

function test_switching_off_with_withdraw_empties_the_lists_and_removes_only_the_addresses_added(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk']);
    $s['nsp']->deactivate($s['id'], true, $s['plesk']);

    same([], $s['esapanel']->zones[100]['zones']);
    same(['192.0.2.1'], $s['plesk']->acl);
    same(false, $s['nsp']->state($s['id'])['active']);
    same([], $s['nsp']->state($s['id'])['listed']);
}

function test_switching_off_and_leaving_the_zones_sends_nothing(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk']);
    $s['nsp']->deactivate($s['id'], false, $s['plesk']);

    same(1, count(zone_puts($s)));
    same(['rossi.example'], $s['esapanel']->zones[100]['zones']);
    same(['192.0.2.1'], $s['plesk']->acl);
}

function test_activating_again_sends_the_zones_that_name_the_secondary(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['nsp']->deactivate($s['id'], true, $s['plesk']);
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1300);

    same(['rossi.example'], $s['esapanel']->zones[100]['zones']);
}

function test_the_plans_read_from_the_esapanel_tell_which_subscriptions_have_nsp(): void
{
    $s = nsp_setup();
    $s['esapanel']->plans = [
        ['id' => 6, 'label' => 'DNS', 'type' => 'client', 'services' => [['code' => 'nsp.dns', 'limits' => []]]],
        ['id' => 3, 'label' => 'Syslog', 'type' => 'client', 'services' => [['code' => 'csp.syslog', 'limits' => []]]],
    ];
    $client = (new Modules_Esapanel_Connections($s['store'], $s['esapanel']))->client($s['id']);
    Modules_Esapanel_Runner::rememberPlans($s['store'], $s['id'], $client->call('GET', 'plans'));

    same([1 => ['id' => 100, 'label' => 'rossi.example', 'suspended' => false]], $s['nsp']->subscriptions($s['id']));
}

function test_when_the_records_cannot_be_read_nothing_is_sent_and_no_zone_starts_leaving(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['plesk']->recordsBroken = true;

    fails(function () use ($s) {
        $s['nsp']->run($s['id'], $s['plesk'], 1000 + Modules_Esapanel_Nsp::RESEND_AFTER);
    }, 'records');
    same(1, count(zone_puts($s)));
    same([], $s['nsp']->state($s['id'])['leaving']);
}

function test_after_leaving_the_zones_a_zone_that_lost_its_record_meanwhile_still_has_its_day(): void
{
    $s = nsp_setup();
    $s['plesk']->ns['shop.rossi.example'] = ['ns2.example.net'];
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['nsp']->deactivate($s['id'], false, $s['plesk']);
    $s['plesk']->ns['shop.rossi.example'] = ['ns1.example.com'];
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 2000);

    same(['rossi.example', 'shop.rossi.example'], $s['esapanel']->zones[100]['zones']);
    same(['shop.rossi.example' => 2000], $s['nsp']->state($s['id'])['leaving']);
}

function test_after_leaving_the_zones_a_subscription_left_without_zones_gets_its_empty_list(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['nsp']->deactivate($s['id'], false, $s['plesk']);
    unset($s['plesk']->domains['rossi.example']);
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 2000);

    same([], $s['esapanel']->zones[100]['zones']);
}

function test_a_zone_naming_a_name_server_of_the_esapanel_not_connected_here_is_told(): void
{
    $s = nsp_setup();
    $s['esapanel']->nameServers = ['ns2.example.net', 'NS3.Example.net.'];
    $s['plesk']->add('bianchi.example', 1, ['ns2.example.net', 'ns3.example.net']);
    $s['plesk']->add('verdi.example', 1, ['ns3.example.net']);
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk']);
    $state = $s['nsp']->state($s['id']);

    same(['bianchi.example' => ['ns3.example.net'], 'verdi.example' => ['ns3.example.net']], $state['unconnected']);
    same(['zones' => ['bianchi.example', 'rossi.example'], 'addresses' => ['203.0.113.10']], $s['esapanel']->zones[100], 'only the zones naming its secondary are sent');
    same(true, in_array('verdi.example', $state['without_ns'], true));
}

function test_a_name_server_connected_directly_with_nsp_active_is_not_told(): void
{
    $s = nsp_setup();
    $s['plesk']->add('verdi.example', 1, ['ns3.example.net']);
    $other = (new Modules_Esapanel_Connections($s['store'], $s['esapanel']))->connect('https://ns3.example.net', 'key')['id'];
    $s['store']->set('nsp.' . $other, ['active' => true, 'secondary' => ['addresses' => ['198.51.100.54'], 'name_server' => 'ns3.example.net', 'name_servers' => ['ns3.example.net'], 'host' => 'ns3', 'at' => 0]]);
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk']);

    same([], $s['nsp']->state($s['id'])['unconnected']);

    $s['store']->set('nsp.' . $other, ['active' => false, 'secondary' => ['addresses' => ['198.51.100.54'], 'name_server' => 'ns3.example.net', 'name_servers' => ['ns3.example.net'], 'host' => 'ns3', 'at' => 0]]);
    $s['nsp']->run($s['id'], $s['plesk']);

    same(['verdi.example' => ['ns3.example.net']], $s['nsp']->state($s['id'])['unconnected'], 'connected but with NSP off, it does not take them');
}

function test_an_esapanel_that_does_not_give_its_name_servers_tells_nothing(): void
{
    $s = nsp_setup();
    $s['esapanel']->nameServers = [];
    $s['plesk']->add('verdi.example', 1, ['ns3.example.net']);
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk']);

    same([], $s['nsp']->state($s['id'])['unconnected']);
}

function test_switching_off_forgets_the_zones_naming_a_name_server_not_connected(): void
{
    $s = nsp_setup();
    $s['plesk']->add('verdi.example', 1, ['ns3.example.net']);
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk']);
    same(['verdi.example' => ['ns3.example.net']], $s['nsp']->state($s['id'])['unconnected']);

    $s['nsp']->deactivate($s['id'], false, $s['plesk']);
    same([], $s['nsp']->state($s['id'])['unconnected']);

    $s['nsp']->activate($s['id']);
    same([], $s['nsp']->state($s['id'])['unconnected'], 'activated again, the list comes back only with the next reading');
}

function test_a_subscription_suspended_gets_no_list_until_it_is_active_again(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $map = $s['store']->get('map.' . $s['id']);
    $map['subscriptions'][1]['suspended_by_us'] = true;
    $s['store']->set('map.' . $s['id'], $map);
    $s['esapanel']->subscriptions[100]['status'] = 'suspended';
    $report = $s['nsp']->run($s['id'], $s['plesk'], 1000 + Modules_Esapanel_Nsp::RESEND_AFTER);

    same([0, []], [$report['sent'], $report['errors']]);
}
