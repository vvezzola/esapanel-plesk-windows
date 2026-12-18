<?php

/**
 * The versions of the extension published on GitHub, and its update with a button of its page: the newest release of
 * the repository, test versions included, when it is newer than the one installed. Plesk installs it from the address
 * of the file of the release, always built here from the repository and the version, never taken as given.
 */
class Modules_Esapanel_Updates
{
    /** The repository of the extension on GitHub. */
    public const REPOSITORY = 'vvezzola/esapanel-plesk-windows';

    /** The file of a release: this, the version, .zip. */
    public const ASSET = 'esapanel-plesk-windows-';

    /** GitHub is asked at most once in this many seconds, unless the page of the update asks again. */
    public const CHECK_EVERY = 21600;

    /** @var Modules_Esapanel_Store */
    private $store;

    /** @var callable */
    private $transport;

    /** @var callable */
    private $installer;

    /**
     * @param  callable|null  $transport  as that of Modules_Esapanel_Client; curl when null
     * @param  callable|null  $installer  function (string $url): void, which installs the file of the release; Plesk when null
     */
    public function __construct(Modules_Esapanel_Store $store, ?callable $transport = null, ?callable $installer = null)
    {
        $this->store = $store;
        $this->transport = $transport ?? [Modules_Esapanel_Client::class, 'curl'];
        $this->installer = $installer ?? [self::class, 'plesk'];
    }

    /**
     * The newest release, when it is newer than the version installed; null otherwise, and when GitHub does not
     * answer and nothing was learnt from it before.
     *
     * @return array{version: string, url: string, page: string}|null
     *
     * @throws Modules_Esapanel_Exception only when $fresh, if GitHub does not answer
     */
    public function available(string $installed, bool $fresh = false, ?int $now = null): ?array
    {
        $now = $now ?? time();
        $known = (array) $this->store->get('update', []);

        if ($fresh || ! isset($known['at']) || $now - (int) $known['at'] >= self::CHECK_EVERY) {
            try {
                $known = ['at' => $now, 'latest' => $this->latest()];
            } catch (Modules_Esapanel_Exception $exception) {
                if ($fresh) {
                    throw $exception;
                }

                // Not again at every page: GitHub is asked again after the same wait.
                $known = ['at' => $now, 'latest' => $known['latest'] ?? null];
            }

            $this->store->set('update', $known);
        }

        $latest = $known['latest'] ?? null;

        return is_array($latest) && version_compare($latest['version'], $installed, '>') ? $latest : null;
    }

    /**
     * Install the release: Plesk downloads its file and upgrades the extension, keeping its settings.
     *
     * @param  array{version: string, url: string, page: string}  $release
     *
     * @throws Modules_Esapanel_Exception
     */
    public function install(array $release): void
    {
        if ($release['url'] !== self::url($release['version'])) {
            throw new Modules_Esapanel_Exception('The update is not a release of the extension.');
        }

        call_user_func($this->installer, $release['url']);
        $this->store->set('update', null);
    }

    /**
     * The address of the file of a version.
     */
    public static function url(string $version): string
    {
        return 'https://github.com/' . self::REPOSITORY . '/releases/download/v' . $version . '/' . self::ASSET . $version . '.zip';
    }

    /**
     * The installation by Plesk, as with "plesk bin extension --upgrade-url".
     */
    public static function plesk(string $url): void
    {
        try {
            $result = pm_ApiCli::call('extension', ['--upgrade-url', $url]);
        } catch (Exception $exception) {
            throw new Modules_Esapanel_Exception('Plesk did not install the update: ' . trim($exception->getMessage()));
        }

        if ((int) ($result['code'] ?? 1) !== 0) {
            throw new Modules_Esapanel_Exception('Plesk did not install the update: ' . trim((string) ($result['stderr'] ?? '') . ' ' . (string) ($result['stdout'] ?? '')));
        }

        // PHP looks at the files again only every few seconds: the page opened at once after the update would mix the
        // compiled files of the old version with those of the new one.
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    /**
     * The newest release with its file, drafts left out.
     *
     * @return array{version: string, url: string, page: string}|null
     *
     * @throws Modules_Esapanel_Exception
     */
    private function latest(): ?array
    {
        [$status, $answer] = call_user_func($this->transport, 'GET', 'https://api.github.com/repos/' . self::REPOSITORY . '/releases?per_page=30', [
            'Accept: application/vnd.github+json',
            'User-Agent: esapanel-plesk',
        ], null);
        $releases = json_decode($answer, true);

        if ($status !== 200 || ! is_array($releases)) {
            throw new Modules_Esapanel_Exception('GitHub did not answer about the versions of the extension (' . ($status === 0 ? (string) ($releases['message'] ?? 'no connection') : 'HTTP ' . $status) . ').');
        }

        $latest = null;

        foreach ($releases as $release) {
            if (! is_array($release) || ! empty($release['draft']) || ! preg_match('/^v(\d+\.\d+\.\d+)$/', (string) ($release['tag_name'] ?? ''), $match)) {
                continue;
            }

            $names = array_map(function ($asset) {
                return is_array($asset) ? (string) ($asset['name'] ?? '') : '';
            }, (array) ($release['assets'] ?? []));

            if (! in_array(self::ASSET . $match[1] . '.zip', $names, true)) {
                continue;
            }

            if ($latest === null || version_compare($match[1], $latest['version'], '>')) {
                $latest = ['version' => $match[1], 'url' => self::url($match[1]), 'page' => 'https://github.com/' . self::REPOSITORY . '/releases/tag/v' . $match[1]];
            }
        }

        return $latest;
    }
}
