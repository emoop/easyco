<?php

namespace App\Mail;

use App\Settings\ShopName;
use App\Settings\StoreLocale;
use EasyCo\Account\Security\SignedLink;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * ACC-1: the customer-account mails. Builds the absolute storefront links (the pages are ACC-3's: /account/verify, /account/reset, /account/email/confirm, /account/login,
 * /account/forgot) and queues SendAccountMailJob. It never throws into a request (a queue that is down must not turn a generic 202 into a 500, nor tell the caller
 * anything): a failure is logged with the template name only.
 */
class AccountMails
{
    public const VERIFY_TTL = 86400;

    public const EMAIL_CONFIRM_TTL = 86400;

    public function __construct(
        private readonly StoreLocale $locale,
        private readonly MailLog $log,
    ) {
    }

    /** SEC-5a: the link is bound to the account's CURRENT password hash and email (SignedLink::accountState): a change of either kills it. The hash never leaves the server. */
    public function verification(string $accountId, string $email, string $passwordHash): void
    {
        $params = SignedLink::params('verify', $accountId, self::VERIFY_TTL, null, SignedLink::accountState($passwordHash, $email));

        $this->queue(MailTemplates::ACCOUNT_VERIFY, $email, ['action_link' => ['url' => $this->url('/account/verify', $params), 'label' => 'verify']]);
    }

    public function alreadyRegistered(string $email): void
    {
        $this->queue(MailTemplates::ACCOUNT_ALREADY_REGISTERED, $email, [
            'login_link' => ['url' => $this->url('/account/login'), 'label' => 'login'],
            'reset_link' => ['url' => $this->url('/account/forgot'), 'label' => 'reset'],
        ]);
    }

    /**
     * SEC-5a.1: `$forRegistration` = the mail answers a registration with the address of an UNVERIFIED account and another password: its first sentence says
     * «finish your registration» instead of «you asked for a new password» (the `intro` scalar; the link and its rules are the same).
     */
    public function passwordReset(string $email, string $token, bool $forRegistration = false): void
    {
        $locale = $this->locale->current();
        $intro = (string) __('mail.password_reset_intro.'.($forRegistration ? 'registration' : 'forgot'), ['shop' => MailHeader::clean((string) ShopName::current(), 80)], $locale);

        $this->queue(MailTemplates::ACCOUNT_PASSWORD_RESET, $email, ['action_link' => ['url' => $this->url('/account/reset', ['token' => $token, 'email' => $email]), 'label' => 'reset']], ['intro' => $intro], $locale);
    }

    public function passwordChanged(string $email): void
    {
        $this->queue(MailTemplates::ACCOUNT_PASSWORD_CHANGED, $email, ['reset_link' => ['url' => $this->url('/account/forgot'), 'label' => 'reset']]);
    }

    /** SEC-5a: `$state` = SignedLink::accountState() of the account (its password hash and its CURRENT email) when the change was asked: a later password change kills the link. */
    public function emailConfirmation(string $accountId, string $newEmail, string $token, string $state): void
    {
        $params = SignedLink::params('email', $accountId, self::EMAIL_CONFIRM_TTL, $token, $state);

        $this->queue(MailTemplates::ACCOUNT_EMAIL_CONFIRM, $newEmail, ['action_link' => ['url' => $this->url('/account/email/confirm', $params), 'label' => 'email_confirm']]);
    }

    public function emailNotice(string $oldEmail): void
    {
        $this->queue(MailTemplates::ACCOUNT_EMAIL_NOTICE, $oldEmail, []);
    }

    /** ACC-4a: the confirmation that the person was forgotten (no link: nothing to click). */
    public function privacyErased(string $email): void
    {
        $this->queue(MailTemplates::PRIVACY_ERASED, $email, []);
    }

    /**
     * ACC-4d: asks the person to confirm that a privacy request is theirs. `$link` is the absolute storefront url with the signed parameters (see privacyConfirmUrl);
     * `$kind` is `export` or `erase`; the request type is written in the mail's own language. No data of the person but the address.
     * `$locale` is the language of the mail (ACC-4e-1: the caller passes the SHOP's default locale, never the admin's own); null = the store locale.
     *
     * @return bool false when the mail could not be queued (the caller must say so)
     */
    public function privacyConfirmation(string $email, string $kind, string $link, int $validDays, ?string $locale = null): bool
    {
        $locale ??= $this->locale->current();

        return $this->queue(MailTemplates::PRIVACY_CONFIRM, $email, ['action_link' => ['url' => $link, 'label' => 'privacy_confirm']], [
            'request_type' => (string) __('mail.privacy_confirm.'.$kind, [], $locale),
            'valid_days' => (string) $validDays,
        ], $locale);
    }

    /**
     * The absolute url of the confirmation page. It lives under /account/..., a prefix the page cache (Varnish) never keeps.
     *
     * @param  array<string, scalar>  $query
     */
    public function privacyConfirmUrl(array $query): string
    {
        return $this->url('/account/privacy/confirm', $query);
    }

    /** @param  array<string, scalar>  $query */
    private function url(string $path, array $query = []): string
    {
        return rtrim((string) config('app.url'), '/').$path.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * @param  array<string, array{url: string, label: string}>  $links
     * @param  array<string, string>  $scalars
     */
    private function queue(string $template, string $email, array $links, array $scalars = [], ?string $locale = null): bool
    {
        $id = null;

        try {
            $locale ??= $this->locale->current();
            $id = $this->reserve($template, $email, $locale);

            SendAccountMailJob::dispatch($template, $email, $locale, $links, 'mail-transactional', $scalars, $id);

            return true;
        } catch (Throwable $e) {
            Log::error('mail.account_dispatch_failed', ['template' => $template, 'exception' => $e::class]);

            // Under the sync driver the job has already run and recorded its own failure: release() removes only an untouched `queued` row.
            if ($id !== null) {
                rescue(fn () => $this->log->release($id), report: false);
            }

            return false;
        }
    }

    /**
     * MAIL-1: the row a failed account mail is seen by: the template and a MASKED recipient, never the link. A row that cannot be written never stops the
     * mail. NOT for `privacy.erased`: that mail goes to a person who has just been forgotten and leaves no record (acc-4-gdpr-design.md section 4).
     */
    private function reserve(string $template, string $email, string $locale): ?int
    {
        if ($template === MailTemplates::PRIVACY_ERASED) {
            return null;
        }

        try {
            return $this->log->reserve([
                'template_key' => $template,
                // every account mail is its own event (a new link each time): the key only has to be unique
                'idempotency_key' => 'account:'.Str::uuid(),
                'category' => 'transactional',
                'to_email' => MailHeader::mask($email),
                'locale' => $locale,
            ]);
        } catch (Throwable $e) {
            Log::warning('mail.log_write_failed', ['template' => $template, 'exception' => $e::class]);

            return null;
        }
    }
}
