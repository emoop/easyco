<?php

namespace EasyCo\Modules;

/** Why a module is not active: a stable code (the «Модули» page translates it) and a plain English detail for the log. */
final readonly class ModuleReason
{
    public const SOURCE = 'source';

    public const MANIFEST_MISSING = 'manifest_missing';

    public const MANIFEST_BROKEN = 'manifest_broken';

    public const CODE_MISMATCH = 'code_mismatch';

    public const DUPLICATE_CODE = 'duplicate_code';

    public const API_RANGE = 'api_range';

    public const DISABLED = 'disabled';

    public function __construct(
        public string $code,
        public string $detail,
    ) {}
}
