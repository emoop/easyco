<?php

namespace EasyCo\Modules;

/**
 * The licence state of an installed module: reads the stored key, verifies it, remembers the answer for the life of this object (the app binds it scoped:
 * one per request or queue job). save()/forget() clear the memo, so a changed key is seen at once. Nothing is read for a module nobody asks about.
 */
final class LicenceChecker
{
    /** @var array<string, LicenceResult> */
    private array $memo = [];

    public function __construct(
        private readonly LicenceStore $store,
        private readonly LicenceVerifier $verifier,
    ) {}

    public function check(ModuleInfo $module): LicenceResult
    {
        return $this->memo[$module->code] ??= $this->compute($module);
    }

    public function save(string $code, string $keyText): void
    {
        $this->store->write($code, trim($keyText));
        unset($this->memo[$code]);
    }

    public function forget(string $code): void
    {
        $this->store->forget($code);
        unset($this->memo[$code]);
    }

    private function compute(ModuleInfo $module): LicenceResult
    {
        try {
            $text = $this->store->read($module->code);
        } catch (LicenceUnreadable) {
            return new LicenceResult(LicenceState::MISSING, 'unreadable');
        }

        if ($text === null || trim($text) === '') {
            return new LicenceResult(LicenceState::MISSING, 'no key');
        }

        return $this->verifier->verify($text, $module->code, $module->releasedOn);
    }
}
