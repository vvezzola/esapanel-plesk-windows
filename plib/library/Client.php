<?php

/**
 * A client of the API v1 of an Esapanel, with the key of an API account. The certificate of the Esapanel is always
 * checked: a panel without a valid certificate cannot be connected.
 */
class Modules_Esapanel_Client
{
    /**
     * Seconds a call may take.
     */
    public const TIMEOUT = 30;

    /** @var string */
    private $url;

    /** @var string */
    private $key;

    /** @var callable */
    private $transport;

    /**
     * @param  string  $url  the address of the Esapanel, such as https://panel.example.com:9943
     * @param  string  $key  the key of the API account
     * @param  callable|null  $transport  function (string $method, string $url, array $headers, ?string $body): array{0: int, 1: string}; curl when null
     */
    public function __construct(string $url, string $key, ?callable $transport = null)
    {
        $this->url = self::normalizeUrl($url);
        $this->key = $key;
        $this->transport = $transport ?? [self::class, 'curl'];
    }

    /**
     * The address of an Esapanel as the extension keeps it: https, no path, no slash at the end.
     *
     * @throws Modules_Esapanel_Exception
     */
    public static function normalizeUrl(string $url): string
    {
        $url = trim($url);

        if (! preg_match('#^https://#i', $url)) {
            $url = 'https://' . preg_replace('#^[a-z]+://#i', '', $url);
        }

        $parts = parse_url($url);

        if ($parts === false || empty($parts['host'])) {
            throw new Modules_Esapanel_Exception('The address of the Esapanel is not valid.');
        }

        return 'https://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
    }

    public function url(): string
    {
        return $this->url;
    }

    /**
     * Call the API: the data of the answer, the whole answer when it has no data.
     *
     * @param  array<string, mixed>|null  $body
     * @param  array<string, scalar>  $query
     * @return array<mixed>
     *
     * @throws Modules_Esapanel_Exception
     */
    public function call(string $method, string $path, ?array $body = null, array $query = []): array
    {
        $url = $this->url . '/api/v1/' . ltrim($path, '/') . ($query === [] ? '' : '?' . http_build_query($query));
        $headers = ['Authorization: Bearer ' . $this->key, 'Accept: application/json'];

        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        [$status, $answer] = call_user_func($this->transport, $method, $url, $headers, $body === null ? null : json_encode($body));
        $decoded = $answer === '' ? [] : json_decode($answer, true);

        if ($status < 200 || $status >= 300) {
            throw new Modules_Esapanel_Exception(self::message($status, is_array($decoded) ? $decoded : []), $status, is_array($decoded) ? ($decoded['errors'] ?? []) : []);
        }

        if (! is_array($decoded)) {
            throw new Modules_Esapanel_Exception('The Esapanel gave an answer that is not JSON.', $status);
        }

        return array_key_exists('data', $decoded) ? (array) $decoded['data'] : $decoded;
    }

    /**
     * Every element of a list of the API, page after page.
     *
     * @param  array<string, scalar>  $query
     * @return list<array<string, mixed>>
     *
     * @throws Modules_Esapanel_Exception
     */
    public function all(string $path, array $query = []): array
    {
        $items = [];

        for ($page = 1; $page <= 1000; $page++) {
            $url = $this->url . '/api/v1/' . ltrim($path, '/') . '?' . http_build_query($query + ['page' => $page, 'per_page' => 100]);
            [$status, $answer] = call_user_func($this->transport, 'GET', $url, ['Authorization: Bearer ' . $this->key, 'Accept: application/json'], null);
            $decoded = json_decode($answer, true);

            if ($status < 200 || $status >= 300 || ! is_array($decoded)) {
                throw new Modules_Esapanel_Exception(self::message($status, is_array($decoded) ? $decoded : []), $status);
            }

            foreach ((array) ($decoded['data'] ?? []) as $item) {
                $items[] = $item;
            }

            $last = $decoded['meta']['last_page'] ?? $page;

            if ($page >= $last) {
                break;
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $decoded
     */
    private static function message(int $status, array $decoded): string
    {
        $text = isset($decoded['message']) && is_string($decoded['message']) ? $decoded['message'] : '';

        switch (true) {
            case $status === 0:
                return 'The Esapanel does not answer' . ($text !== '' ? ': ' . $text : '.');
            case $status === 401:
                return 'The key is not valid, or it was revoked.';
            case $status === 403:
                return 'The API account cannot do this' . ($text !== '' ? ': ' . $text : '.');
            default:
                return 'The Esapanel answered ' . $status . ($text !== '' ? ': ' . $text : '.');
        }
    }

    /**
     * The transport with curl: the certificate and its name are checked.
     *
     * @param  list<string>  $headers
     * @return array{0: int, 1: string}
     */
    public static function curl(string $method, string $url, array $headers, ?string $body): array
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        // The PHP of Plesk on Windows may have no file of certificate authorities: those of Windows are trusted too.
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($handle, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }

        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $answer = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($answer === false) {
            return [0, json_encode(['message' => $error])];
        }

        return [$status, (string) $answer];
    }
}
