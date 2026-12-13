<?php

namespace App\Mail\Check;

use App\Settings\Contracts\SiteSettingsRepository;

/** The last saved check, so the settings page can show it on the next visit. It holds lang keys and parameters only, never a secret. */
final class LastMailCheck
{
    private const KEY = 'mail.check.last';

    public function __construct(
        private readonly SiteSettingsRepository $settings,
    ) {
    }

    /** A blocking failure (only «check again» stores one) becomes the first, failed line. */
    public function put(MailCheckResult $result): void
    {
        $lines = $result->failure === null ? $result->lines : [['ok' => false] + $result->failure, ...$result->lines];

        $this->settings->set(self::KEY, (string) json_encode(['at' => $result->checkedAt, 'lines' => $lines], JSON_UNESCAPED_UNICODE));
    }

    public function get(): ?MailCheckResult
    {
        $stored = json_decode((string) $this->settings->get(self::KEY), true);

        return is_array($stored) && isset($stored['at'], $stored['lines']) ? new MailCheckResult(null, $stored['lines'], (int) $stored['at']) : null;
    }
}
