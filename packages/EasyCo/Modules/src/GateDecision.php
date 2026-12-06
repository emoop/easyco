<?php

namespace EasyCo\Modules;

final readonly class GateDecision
{
    public function __construct(
        public bool $allowed,
        public GateReason $reason,
    ) {}
}
