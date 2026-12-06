<?php

namespace EasyCo\Modules;

/**
 * The licence state of an installed module: reads the stored key, verifies it, remembers the answer for the life of this object (the app binds it scoped:
 * one per request or queue job). save()/forget() clear the memo, so a changed key is seen at once. Nothing is read for a module nobody asks about.
 */
final class LicenceChecker
{
    /** The details of a MISSING result that is not simply «no key stored»: the page words them differently. */
    public const UNREADABLE = 'unreadable';

    public const UNAVAILABLE = 'unavailable';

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

    /** The last $length characters of the stored key, for the page to show a masked tail (null when none can be read). Never the whole key; not kept in any result. */
    public function tail(string $code, int $length = 6): ?string
    {
        try {
            $text = trim((string) $this->store->read($code));
        } catch (\Throwable) {
            return null;
        }

        return $text === '' ? null : substr($text, -$length);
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
            return new LicenceResult(LicenceState::MISSING, self::UNREADABLE);
        } catch (\Throwable) {
            // ANY other failure of the store (a database hiccup) is «no key we can use right now»: it never reaches a caller of the gate, and nothing of it is kept
            return new LicenceResult(LicenceState::MISSING, self::UNAVAILABLE);
        }

        if ($text === null || trim($text) === '') {
            return new LicenceResult(LicenceState::MISSING, 'no key');
        }

        return $this->verifier->verify($text, $module->code, $module->releasedOn);
    }
}
