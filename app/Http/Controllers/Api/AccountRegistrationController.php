<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\AccountMails;
use App\Rules\ValidEmailAddress;
use App\Security\Honeypot;
use EasyCo\Account\Account;
use EasyCo\Account\Contracts\AccountRepository;
use EasyCo\Account\Contracts\PasswordHasher;
use EasyCo\Account\Exceptions\EmailAlreadyRegisteredException;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Extensibility\Hook;
use EasyCo\Values\EmailAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Registration — see account-domain-design.md §5/§6 and account-security.md (ACC-1).
 *
 * REGISTRATION NEVER REVEALS WHETHER AN EMAIL EXISTS: after the same validation every request gets the same 202 and the same body, inside a Timebox (the same
 * minimum duration for every path):
 *  - a NEW address: an account is created UNVERIFIED and a verification mail is sent. Registration does not log in;
 *  - the address of a VERIFIED account: nothing changes, an «already registered» mail (links to log in and to reset the password) goes to that address;
 *  - the address of an UNVERIFIED account (SEC-5a): NOTHING on the account changes (before SEC-5a its password was replaced, and a verify link sent earlier then
 *    activated the account under the second registrant's password: finding F1). With the SAME password as the account's, a fresh verification mail (the person
 *    who lost the first one); with ANOTHER password, a password-reset mail: a verify link would activate the account under the FIRST registrant's password, who
 *    may not be the mailbox owner, while the reset lets the mailbox owner set their own password (which also verifies the email, see AccountPasswordController);
 *  - a soft-deleted account's address: nothing (its email stays reserved).
 * Every path does exactly ONE bcrypt (a hash, or the check against the unverified account's hash), so the Timebox covers the rest.
 * At most 3 mails an hour go to one address from this endpoint (a silent skip: the answer is the same), so it cannot be used to flood a mailbox.
 */
class AccountRegistrationController extends Controller
{
    use AccountApi;

    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly PasswordHasher $passwordHasher,
        private readonly AccountMails $mails,
    ) {
    }

    /**
     * max:254 on the email — the WIDEST address that can actually be registered (accounts.email is a varchar(255) and the Account domain's filter_var refuses
     * anything longer than 254); the password is bounded by PasswordPolicy (8-72 BYTES: bcrypt reads no more), so a multi-kilobyte password is a 422 and is never hashed.
     * The 254 written here is a stop-gap until VAL-3's EmailAddress owns the number.
     */
    public function store(Request $request): JsonResponse
    {
        // P8d: the honeypot (the storefront has no registration form yet: a form that is added later renders `storefront.partials.honeypot`)
        Honeypot::check($request, 'registration', 'email');

        $validated = $request->validate([
            'email' => ['required', 'string', new ValidEmailAddress()],
            'password' => 'required|string|confirmed',
        ]);

        $this->assertAcceptablePassword($validated['password'], $validated['email']);

        $this->timeboxed(fn () => $this->register(EmailAddress::from($validated['email']), $validated['password']));

        return response()->json(['message' => $this->says('register.accepted')], 202);
    }

    private function register(EmailAddress $address, string $password): void
    {
        $email = $address->value();
        $existing = $this->accountOf($email, true);

        if ($existing === null) {
            $hash = $this->passwordHasher->hash($password);

            try {
                $account = Account::register($address, $hash);
                $this->accounts->save($account);

                $id = (string) $account->id();
                $this->sendOnce($email, fn () => $this->mails->verification($id, $email, $hash));
                // account.registered — app-layer only, per CLAUDE.md rule 10; arguments: the account id only (ACC-1: never the hash)
                Hook::fire('account.registered', $id);

                return;
            } catch (EmailAlreadyRegisteredException) {
                // lost a race with the same address: handled as an existing one (this rare path may do a second bcrypt below)
                $existing = $this->accountOf($email, true);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['email' => [(string) __('validation.email', ['attribute' => 'email'], app(\App\Settings\StoreLocale::class)->current())]]);
            }

            if ($existing === null) {
                return;
            }
        }

        if ($existing->trashed() || $existing->email_verified_at !== null) {
            $this->passwordHasher->hash($password); // the one bcrypt of every path, done for nothing here

            $this->existingAccount($email, $existing, false);

            return;
        }

        // an unverified account: its one bcrypt is the comparison with the typed password
        $this->existingAccount($email, $existing, Hash::check($password, (string) $existing->password));
    }

    /** SEC-5a: an address that already has an account. Nothing on the account is ever written here, whatever its state. */
    private function existingAccount(string $email, AccountModel $existing, bool $samePassword): void
    {
        if ($existing->trashed()) {
            return;
        }

        if ($existing->email_verified_at !== null) {
            $this->sendOnce($email, fn () => $this->mails->alreadyRegistered($email));

            return;
        }

        if ($samePassword) {
            $this->sendOnce($email, fn () => $this->mails->verification((string) $existing->getKey(), $email, (string) $existing->password));

            return;
        }

        $this->sendOnce($email, fn () => $this->mails->passwordReset($email, $this->newPasswordResetToken($email), true));
    }

    private function sendOnce(string $email, \Closure $send): void
    {
        if (! $this->overBudget('register-mail', $email)) {
            $send();
        }
    }
}
