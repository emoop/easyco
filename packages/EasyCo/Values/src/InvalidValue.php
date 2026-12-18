<?php

namespace EasyCo\Values;

use InvalidArgumentException;

/** A value a value object refused. `reason()` is a stable code (`email.invalid`, `phone.needs_country`), never a finished sentence: the boundary turns it into text. */
final class InvalidValue extends InvalidArgumentException
{
    public function __construct(private readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
