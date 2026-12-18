<?php

/**
 * Where the extension keeps what it knows: the Esapanel connected, the plans linked, the correspondence between the
 * objects of Plesk and those of the Esapanel. In the settings of the extension in Plesk; the keys of the API accounts
 * encrypted. The tests use an array instead.
 */
class Modules_Esapanel_Store
{
    /**
     * Plesk refuses a setting longer than 5000 characters (pm_Settings::set). A longer value is kept in pieces of at
     * most this length, under <name>#1, <name>#2...; <name> itself then holds CHUNKED followed by their number.
     */
    public const PIECE = 4000;

    /** Starts the value of a setting kept in pieces: JSON never starts with it. */
    private const CHUNKED = '@chunks:';

    /** @var array<string, string>|null */
    private $memory;

    /**
     * @param  array<string, string>|null  $memory  an array instead of the settings of Plesk, for the tests
     */
    public function __construct(?array $memory = null)
    {
        $this->memory = $memory;
    }

    /**
     * A value kept as JSON.
     *
     * @param  mixed  $default
     * @return mixed
     */
    public function get(string $name, $default = null)
    {
        $raw = $this->read($name);

        if ($raw !== null && strpos($raw, self::CHUNKED) === 0) {
            $raw = '';
            for ($piece = 1, $count = (int) substr($this->read($name), strlen(self::CHUNKED)); $piece <= $count; $piece++) {
                $raw .= (string) $this->read($name . '#' . $piece);
            }
        }

        if ($raw === null || $raw === '') {
            return $default;
        }

        $value = json_decode($raw, true);

        return $value === null ? $default : $value;
    }

    /**
     * @param  mixed  $value  null removes it
     */
    public function set(string $name, $value): void
    {
        $raw = $value === null ? null : json_encode($value);
        $before = $this->read($name);
        $had = $before !== null && strpos($before, self::CHUNKED) === 0 ? (int) substr($before, strlen(self::CHUNKED)) : 0;
        $pieces = $raw === null || strlen($raw) <= self::PIECE ? [] : str_split($raw, self::PIECE);

        foreach ($pieces as $index => $piece) {
            $this->write($name . '#' . ($index + 1), $piece);
        }

        $this->write($name, $pieces === [] ? $raw : self::CHUNKED . count($pieces));

        // The pieces of a longer value written before are not left behind.
        for ($piece = count($pieces) + 1; $piece <= $had; $piece++) {
            $this->write($name . '#' . $piece, null);
        }
    }

    private function read(string $name): ?string
    {
        $raw = $this->memory !== null ? ($this->memory[$name] ?? null) : pm_Settings::get($name);

        return $raw === null ? null : (string) $raw;
    }

    /**
     * @param  string|null  $raw  null removes it
     */
    private function write(string $name, ?string $raw): void
    {
        if ($raw !== null && strlen($raw) > 5000) {
            throw new LogicException('A setting of Plesk holds at most 5000 characters: ' . $name);
        }

        if ($this->memory === null) {
            pm_Settings::set($name, $raw);
        } elseif ($raw === null) {
            unset($this->memory[$name]);
        } else {
            $this->memory[$name] = $raw;
        }
    }

    /**
     * What the settings hold, for the tests.
     *
     * @return array<string, string>
     */
    public function raw(): array
    {
        return $this->memory ?? [];
    }

    /**
     * A secret, kept encrypted.
     */
    public function secret(string $name): ?string
    {
        if ($this->memory !== null) {
            return $this->memory['secret:' . $name] ?? null;
        }

        $value = pm_Settings::getDecrypted($name);

        return $value === null || $value === '' ? null : (string) $value;
    }

    public function setSecret(string $name, ?string $value): void
    {
        if ($this->memory !== null) {
            if ($value === null) {
                unset($this->memory['secret:' . $name]);
            } else {
                $this->memory['secret:' . $name] = $value;
            }

            return;
        }

        if ($value === null) {
            pm_Settings::set($name, null);
        } else {
            pm_Settings::setEncrypted($name, $value);
        }
    }
}
