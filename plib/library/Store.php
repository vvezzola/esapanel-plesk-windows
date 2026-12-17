<?php

/**
 * Where the extension keeps what it knows: the Esapanel connected, the plans linked, the correspondence between the
 * objects of Plesk and those of the Esapanel. In the settings of the extension in Plesk; the keys of the API accounts
 * encrypted. The tests use an array instead.
 */
class Modules_Esapanel_Store
{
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
        $raw = $this->memory !== null ? ($this->memory[$name] ?? null) : pm_Settings::get($name);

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

        if ($this->memory !== null) {
            if ($raw === null) {
                unset($this->memory[$name]);
            } else {
                $this->memory[$name] = $raw;
            }

            return;
        }

        pm_Settings::set($name, $raw);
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
