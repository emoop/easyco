<?php

namespace App\Services;

use EasyCo\Values\PhoneNumber;

/**
 * VAL-3: `PhoneParse` is listed in module-api.md (the value `PhoneNumbers::parse()` returns), so its name stays. What `parse()` returns is now `EasyCo\Values\PhoneNumber`, and this name is an
 * alias of it: a module that type-hints `PhoneParse`, or reads its public properties (`e164`, `region`, `type`, `isFixedLine`), is unchanged. Core code names `PhoneNumber`.
 */
class_alias(PhoneNumber::class, PhoneParse::class);
