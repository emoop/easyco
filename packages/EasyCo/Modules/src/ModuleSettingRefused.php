<?php

namespace EasyCo\Modules;

use RuntimeException;

/** A module asked ModuleSettings for a key that is not its own (SEC-5d). Carries a closed reason; the key itself is never put in the message. */
final class ModuleSettingRefused extends RuntimeException
{
    public const NOT_OWN_KEY = 'not_own_key';

    public const RESERVED = 'reserved';

    public const BAD_KEY = 'bad_key';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('A module may only use its own settings, modules.<code>.<name>: '.$reason);
    }
}
