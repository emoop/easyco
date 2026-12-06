<?php

namespace App\Modules;

use App\Settings\Contracts\SiteSettingsRepository;
use EasyCo\Modules\LicenceStore;
use EasyCo\Modules\LicenceUnreadable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/** A module's licence key: site setting `modules.<code>.licence`, encrypted with the app key (like the courier secrets). A value that cannot be decrypted (the app key changed) is LicenceUnreadable. */
final class SiteLicenceStore implements LicenceStore
{
    public function __construct(private readonly SiteSettingsRepository $settings) {}

    public static function key(string $code): string
    {
        return 'modules.'.$code.'.licence';
    }

    public function read(string $code): ?string
    {
        $stored = $this->settings->get(self::key($code));
        if ($stored === null || $stored === '') {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            throw new LicenceUnreadable;
        }
    }

    public function write(string $code, string $keyText): void
    {
        $this->settings->set(self::key($code), Crypt::encryptString($keyText));
    }

    public function forget(string $code): void
    {
        $this->settings->forget(self::key($code));
    }
}
