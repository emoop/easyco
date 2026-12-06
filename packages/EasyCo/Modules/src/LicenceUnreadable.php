<?php

namespace EasyCo\Modules;

/** A stored key exists but cannot be read back. The message never holds the key. */
final class LicenceUnreadable extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('the stored licence key cannot be read');
    }
}
