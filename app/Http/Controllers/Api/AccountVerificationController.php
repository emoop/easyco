<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\AccountMails;
use App\Security\Lockout\CustomerLoginLockout;
use App\Security\SecurityMode;
use App\Services\GuestOrderAttacher;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Account\Security\SignedLink;
use EasyCo\Extensibility\Hook;
use EasyCo\Values\EmailAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * ACC-1: email verification. The link in the mail (`/account/verify?id=…&expires=…&signature=…`, signed, 24 h) is consumed here by the storefront page (ACC-3),
 * which forwards the three parameters. A VERIFY LINK IS NOT A LOGIN: it never logs anyone in (not even a browser that is already this account's: an unverified
 * account cannot be logged in).
 *
 * SEC-5a (finding F1): the link is bound to the account's state (SignedLink::accountState: its password hash and email when the link was made), so a link made
 * before the password or the email changed is the generic 422.
 *
 * SEC-5a.1 (owner decision): verifying needs the MAILBOX AND THE PASSWORD together. An attacker who registered someone else's address cannot get it verified by
 * the mailbox owner clicking the (unsolicited) link, nor through «resend»: the owner does not know the attacker's password. So:
 *  - expired / tampered / unknown / stale-state link → one generic 422 (`verify.invalid`), whatever else was sent;
 *  - a valid link of an account that is ALREADY verified → 200 `verify.already` (code `already_verified`), no password needed, no hook, no attach;
 *  - a valid link of an unverified account: `password` required (422 field error). It is checked inside the Timebox with ONE bcrypt, through the customer
 *    login lockout (CustomerLoginLockout, keyed by the account's email + IP, the same SECURITY_MODE rule as the login): a locked pair gets the wrong-password answer
 *    before the password is looked at; a wrong password is counted and is a 422 field error `password` (`verify.password_wrong`, code `password_wrong`), nothing
 *    changes. Right password → verified (the update is conditional on the state it checked, so two clicks at once verify once), hook `account.verified`,
 *    the guest orders attached (GuestOrderAttacher, SEC-4a.1 rows excluded), lockout counter reset. Still no login.
 */
class AccountVerificationController extends Controller
{
    use AccountApi;

    public function __construct(
        private readonly AccountMails $mails,
        private readonly GuestOrderAttacher $attacher,
        private readonly CustomerLoginLockout $lockout,
    ) {
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'required|string|max:20',
            'expires' => 'required',
            'signature' => 'required|string|max:128',
            'password' => 'nullable|string|max:255',
        ]);

        $account = ctype_digit($data['id']) ? AccountModel::find($data['id']) : null;

        if ($account === null || ! SignedLink::valid('verify', $data['id'], $data['expires'], $data['signature'], '', SignedLink::accountState((string) $account->password, (string) $account->email))) {
            return response()->json(['message' => $this->says('verify.invalid')], 422);
        }

        if ($account->email_verified_at !== null) {
            return response()->json(['message' => $this->says('verify.already'), 'code' => 'already_verified']);
        }

        $password = (string) ($data['password'] ?? '');

        if ($password === '') {
            return $this->passwordError('verify.password_required', 'password_required');
        }

        $email = (string) $account->email;
        $ip = (string) $request->ip();

        if (! $this->timeboxed(fn (): bool => $this->passwordMatches($account, $email, $password, $ip))) {
            return $this->passwordError('verify.password_wrong', 'password_wrong');
        }

        // the write is conditional on exactly the state the link and the password were checked against
        $verified = AccountModel::query()->whereKey($account->getKey())
            ->whereNull('email_verified_at')
            ->where('password', (string) $account->password)
            ->where('email', $email)
            ->update(['email_verified_at' => now()]) === 1; // the Eloquent builder also sets updated_at

        if (! $verified) {
            return response()->json(['message' => $this->says('verify.invalid')], 422);
        }

        $this->lockout->recordSuccess($email, $ip);
        $account->refresh();

        Hook::fire('account.verified', (string) $account->getKey());

        // ACC-2: the mailbox (and the password) is proven: the guest orders of this address become the account's (never throws; a failure is retried by the next
        // trigger / the command). SEC-4a.1: an order with an order_attach_requests row is never taken here (GuestOrderAttacher::attach)
        $this->attacher->attach($account);

        return response()->json(['message' => $this->says('verify.done')]);
    }

    /** the customer login lockout first (a locked pair is a wrong password, unread), then ONE bcrypt; a wrong password is counted */
    private function passwordMatches(AccountModel $account, string $email, string $password, string $ip): bool
    {
        if ($this->lockout->lockedFor($email, $ip) > 0 && SecurityMode::decide($this->lockout->rule(), ['email_hash' => $this->lockout::hash($email), 'ip' => $ip])) {
            return false;
        }

        if (Hash::check($password, (string) $account->password)) {
            return true;
        }

        $this->lockout->recordFailure($email, $ip);

        return false;
    }

    private function passwordError(string $key, string $code): JsonResponse
    {
        $message = $this->says($key);

        return response()->json(['message' => $message, 'code' => $code, 'errors' => ['password' => [$message]]], 422);
    }

    /** always 202; sends only for an existing unverified account, at most 3 an hour per address */
    public function resend(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:'.EmailAddress::MAX_LENGTH]]);

        $this->timeboxed(function () use ($data): void {
            $over = $this->overBudget('verify-resend', $data['email']);
            $account = $this->accountOf($data['email']);

            if (! $over && $account !== null && $account->email_verified_at === null) {
                $this->mails->verification((string) $account->getKey(), $account->email, (string) $account->password);
            }
        });

        return response()->json(['message' => $this->says('verify.resend_accepted')], 202);
    }
}
