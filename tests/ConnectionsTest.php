<?php

function connections_with(FakeEsapanel $esapanel, ?Modules_Esapanel_Store $store = null): Modules_Esapanel_Connections
{
    return new Modules_Esapanel_Connections($store ?? new Modules_Esapanel_Store([]), $esapanel);
}

function test_a_connection_keeps_the_address_the_key_and_the_modules_offered(): void
{
    $store = new Modules_Esapanel_Store([]);
    $connection = connections_with(new FakeEsapanel(), $store)->connect('panel.example.com:9943/login', ' key-1 ');

    same('https://panel.example.com:9943', $connection['url']);
    same(7, $connection['customer_id']);
    same(['nsp'], $connection['modules'], 'only the modules active and sold');
    same('key-1', $store->secret('key.' . $connection['id']));
    same([$connection['id']], array_keys($store->get('connections')));
}

function test_an_account_of_the_administrator_or_of_a_customer_is_refused(): void
{
    foreach (['admin', 'client'] as $tier) {
        $esapanel = new FakeEsapanel();
        $esapanel->me['customer']['tier'] = $tier;
        $store = new Modules_Esapanel_Store([]);

        fails(function () use ($esapanel, $store) {
            connections_with($esapanel, $store)->connect('https://panel.example.com', 'key');
        }, 'must belong to the reseller of this Plesk server');
        same([], $store->get('connections', []), 'nothing kept');
    }
}

function test_a_role_that_cannot_manage_customers_and_subscriptions_is_refused(): void
{
    $esapanel = new FakeEsapanel();
    $esapanel->me['actions'] = ['/core/customers.list'];

    fails(function () use ($esapanel) {
        connections_with($esapanel)->connect('https://panel.example.com', 'key');
    }, 'Hosting panel');
}

function test_the_same_esapanel_and_account_cannot_be_connected_twice(): void
{
    $connections = connections_with(new FakeEsapanel());
    $connections->connect('https://panel.example.com', 'key');

    fails(function () use ($connections) {
        $connections->connect('https://PANEL.example.com/', 'key');
    }, 'already connected');
}

function test_a_key_refused_by_the_esapanel_is_told_plainly(): void
{
    $esapanel = new FakeEsapanel();
    $esapanel->down = 401;

    fails(function () use ($esapanel) {
        connections_with($esapanel)->connect('https://panel.example.com', 'key');
    }, 'not valid, or it was revoked');
}

function test_an_esapanel_that_does_not_answer_is_told_plainly(): void
{
    $esapanel = new FakeEsapanel();
    $esapanel->down = 0;

    fails(function () use ($esapanel) {
        connections_with($esapanel)->connect('https://panel.example.com', 'key');
    }, 'does not answer');
}

function test_the_address_is_always_https_without_a_path(): void
{
    same('https://panel.example.com', Modules_Esapanel_Client::normalizeUrl('http://Panel.Example.com/some/path'));
    same('https://panel.example.com:9943', Modules_Esapanel_Client::normalizeUrl(' panel.example.com:9943 '));

    fails(function () {
        Modules_Esapanel_Client::normalizeUrl('https://');
    }, 'not valid');
}

function test_disconnecting_forgets_the_key_and_the_correspondence(): void
{
    $store = new Modules_Esapanel_Store([]);
    $connections = connections_with(new FakeEsapanel(), $store);
    $id = $connections->connect('https://panel.example.com', 'key')['id'];
    $store->set('links.' . $id, ['guid' => 6]);
    $store->set('map.' . $id, ['customers' => [2 => 100]]);

    $connections->disconnect($id);

    same([], $store->get('connections'));
    same(null, $store->secret('key.' . $id));
    same(null, $store->get('links.' . $id));
    same(null, $store->get('map.' . $id));
}
