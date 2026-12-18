<?php

function test_a_short_value_is_kept_in_one_setting(): void
{
    $store = new Modules_Esapanel_Store([]);
    $store->set('nsp.a', ['zones' => ['example.com']]);

    same(['zones' => ['example.com']], $store->get('nsp.a'));
    same(['nsp.a'], array_keys($store->raw()), 'no pieces');
}

function test_a_value_longer_than_a_setting_of_plesk_is_kept_in_pieces(): void
{
    $store = new Modules_Esapanel_Store([]);
    $zones = [];
    for ($i = 0; $i < 400; $i++) {
        $zones['zone-' . $i . '.example.com'] = ['axfr' => ['192.0.2.' . ($i % 250), '2001:db8::' . $i]];
    }
    $store->set('nsp.a', ['zones' => $zones]);

    same(['zones' => $zones], $store->get('nsp.a'), 'read back whole');
    foreach ($store->raw() as $name => $raw) {
        if (strlen($raw) > 5000) {
            throw new RuntimeException($name . ' is ' . strlen($raw) . ' characters long');
        }
    }
    same(true, count($store->raw()) > 2, 'more than one piece');
}

function test_a_value_getting_shorter_leaves_no_pieces_behind(): void
{
    $store = new Modules_Esapanel_Store([]);
    $store->set('nsp.a', ['text' => str_repeat('x', 3 * Modules_Esapanel_Store::PIECE)]);
    $store->set('nsp.a', ['text' => str_repeat('y', Modules_Esapanel_Store::PIECE + 10)]);

    same(['text' => str_repeat('y', Modules_Esapanel_Store::PIECE + 10)], $store->get('nsp.a'));
    $names = array_keys($store->raw());
    sort($names);
    same(['nsp.a', 'nsp.a#1', 'nsp.a#2'], $names);

    $store->set('nsp.a', ['text' => 'short']);
    same(['nsp.a'], array_keys($store->raw()), 'back to one setting');
    same(['text' => 'short'], $store->get('nsp.a'));

    $store->set('nsp.a', ['text' => str_repeat('z', 2 * Modules_Esapanel_Store::PIECE)]);
    $store->set('nsp.a', null);
    same([], $store->raw(), 'removed with its pieces');
    same('gone', $store->get('nsp.a', 'gone'));
}

function test_a_value_written_before_the_pieces_is_still_read(): void
{
    $store = new Modules_Esapanel_Store(['map.a' => json_encode(['customers' => [3 => 7]])]);

    same(['customers' => [3 => 7]], $store->get('map.a'));
}
