<?php

/**
 * @param  list<array<string, mixed>>  $releases
 */
function github_releases(array $releases, int $status = 200, ?int &$calls = null): callable
{
    $calls = 0;

    return function (string $method, string $url) use ($releases, $status, &$calls): array {
        $calls++;
        same('https://api.github.com/repos/' . Modules_Esapanel_Updates::REPOSITORY . '/releases?per_page=30', $url);

        return [$status, json_encode($releases)];
    };
}

/**
 * @return array<string, mixed>
 */
function github_release(string $version, bool $draft = false, ?string $asset = null): array
{
    return ['tag_name' => 'v' . $version, 'draft' => $draft, 'prerelease' => true, 'assets' => [['name' => $asset ?? Modules_Esapanel_Updates::ASSET . $version . '.zip']]];
}

function test_the_newest_release_with_its_file_is_offered_test_versions_included(): void
{
    $updates = new Modules_Esapanel_Updates(new Modules_Esapanel_Store([]), github_releases([
        github_release('0.5.3'), github_release('0.6.0', true), github_release('0.5.10'), github_release('0.5.9', false, 'other.zip'), ['tag_name' => 'nightly', 'assets' => []],
    ]));

    same([
        'version' => '0.5.10',
        'url' => 'https://github.com/vvezzola/esapanel-plesk-windows/releases/download/v0.5.10/esapanel-plesk-windows-0.5.10.zip',
        'page' => 'https://github.com/vvezzola/esapanel-plesk-windows/releases/tag/v0.5.10',
    ], $updates->available('0.5.3'), 'drafts and releases without the file left out, versions compared as numbers');
    same(null, (new Modules_Esapanel_Updates(new Modules_Esapanel_Store([]), github_releases([github_release('0.5.3')])))->available('0.5.3'), 'nothing newer');
}

function test_github_is_asked_again_only_after_the_wait_or_from_the_page_of_the_update(): void
{
    $store = new Modules_Esapanel_Store([]);
    $updates = new Modules_Esapanel_Updates($store, github_releases([github_release('0.5.4')], 200, $calls));

    $updates->available('0.5.3', false, 1000);
    same('0.5.4', $updates->available('0.5.3', false, 1000 + Modules_Esapanel_Updates::CHECK_EVERY - 1)['version']);
    same(1, $calls, 'from what was learnt');

    $updates->available('0.5.3', false, 1000 + Modules_Esapanel_Updates::CHECK_EVERY);
    $updates->available('0.5.3', true, 1000 + Modules_Esapanel_Updates::CHECK_EVERY);
    same(3, $calls);
}

function test_github_not_answering_hides_nothing_learnt_and_says_why_on_the_page_of_the_update(): void
{
    $store = new Modules_Esapanel_Store(['update' => json_encode(['at' => 0, 'latest' => ['version' => '0.5.4', 'url' => Modules_Esapanel_Updates::url('0.5.4'), 'page' => 'p']])]);
    $updates = new Modules_Esapanel_Updates($store, github_releases([], 503, $calls));

    same('0.5.4', $updates->available('0.5.3', false, Modules_Esapanel_Updates::CHECK_EVERY)['version'], 'what was learnt before');
    $updates->available('0.5.3', false, Modules_Esapanel_Updates::CHECK_EVERY + 10);
    same(1, $calls, 'not again at every page');

    fails(function () use ($updates) {
        $updates->available('0.5.3', true);
    }, 'GitHub did not answer about the versions of the extension (HTTP 503)');
}

function test_the_update_installs_only_the_file_of_a_release_of_the_repository(): void
{
    $installed = [];
    $store = new Modules_Esapanel_Store([]);
    $updates = new Modules_Esapanel_Updates($store, github_releases([github_release('0.5.4')]), function (string $url) use (&$installed): void {
        $installed[] = $url;
    });

    $release = $updates->available('0.5.3');
    $updates->install($release);
    same([Modules_Esapanel_Updates::url('0.5.4')], $installed);
    same(null, $store->get('update'), 'asked again after the update');

    fails(function () use ($updates) {
        $updates->install(['version' => '0.5.4', 'url' => 'https://example.com/esapanel-plesk-0.5.4.zip', 'page' => 'p']);
    }, 'not a release of the extension');
    same(1, count($installed), 'nothing else installed');
}
