<?php

/**
 * A call to the Esapanel that did not succeed: the message is for the administrator of Plesk, the status is the HTTP
 * status (0 when the Esapanel did not answer, -1 for a problem with the data of Plesk), the errors are those of the fields.
 */
class Modules_Esapanel_Exception extends Exception
{
    /** @var array<string, list<string>> */
    private $errors;

    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(string $message, int $status = 0, array $errors = [])
    {
        parent::__construct($message, $status);
        $this->errors = $errors;
    }

    /**
     * A problem with the data of Plesk, such as a customer without email: it concerns one subscription only.
     */
    public static function plesk(string $message): self
    {
        return new self($message, -1);
    }

    /**
     * Whether the whole synchronization must stop: the Esapanel does not answer, or the key no longer works.
     */
    public function stopsTheRun(): bool
    {
        return $this->getCode() === 0 || $this->getCode() === 401;
    }

    public function status(): int
    {
        return $this->getCode();
    }

    /**
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Whether a field was refused.
     */
    public function hasError(string $field): bool
    {
        return isset($this->errors[$field]);
    }
}
