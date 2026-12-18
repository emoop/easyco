<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\AccountMails;
use App\Rules\ValidEmailAddress;
use App\Services\GuestOrderAttacher;
use EasyCo\Account\Contracts\AccountRepository;
use EasyCo\Account\Exceptions\EmailAlreadyRegisteredException;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Account\Security\AccountSessionVersion;
use EasyCo\Account\Security\SignedLink;
use EasyCo\Extensibility\Hook;
use EasyCo\Values\EmailAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * ACC-1: changing the email of a logged-in customer.
 *
 *  - request: the current password is checked first (422 on `current_password`); then ALWAYS 202 (an address that is taken, or the current one, gets the same answer and
 *    no mail). A pending change (one per account, own table, only the token's hash) gets a signed 24 h link to the NEW address and a notice to the OLD one. The account's
 *    email does NOT change here.
 *  - confirm (the link; works from any browser, the signature is the proof): the email changes only now. If the new address was taken meanwhile → the generic 422 (no
 *    enumeration). Success → email changed and verified, session version bumped, hook `account.email_changed`.
 *  - SEC-5a: the link is also bound to the account's state when the change was asked (SignedLink::accountState: password hash + the email of then): a password
 *    reset or change in between (the owner taking the account back) kills a pending change, so it cannot be completed by whoever asked for it.
 *    The pending address is never the account's email before the confirmation: login, promo identity and guest-order attach all read `accounts.email`.
 */
class AccountEmailController extends Controller
{
    use AccountApi;

    public function __construct(
        private readonly AccountMails $mails,
        private readonly GuestOrderAttacher $attacher,
        private readonly AccountRepository $accounts,
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => 'required|string|max:255',
            'email' => ['required', 'string', new ValidEmailAddress()],
        ]);

        /** @var AccountModel $account */
        $account = Auth::guard('customer')->user();

        if (! Hash::check($data['current_password'], (string) $account->password)) {
            return response()->json(['message' => $this->says('password.current_wrong'), 'errors' => ['current_password' => [$this->says('password.current_wrong')]]], 422);
        }

        $new = EmailAddress::from($data['email'])->value();

        $this->timeboxed(function () use ($account, $new): void {
            if ($this->overBudget('email-change.'.$account->getKey(), $account->email) || $new === $account->email || $this->accountOf($new, true) !== null) {
                return;
            }

            $token = Str::random(48);

            DB::table('account_email_changes')->upsert(
                [['account_id' => $account->getKey(), 'new_email' => $new, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addSeconds(AccountMails::EMAIL_CONFIRM_TTL), 'created_at' => now()]],
                ['account_id'],
                ['new_email', 'token_hash', 'expires_at', 'created_at'],
            );

            $this->mails->emailConfirmation((string) $account->getKey(), $new, $token, SignedLink::accountState((string) $account->password, (string) $account->email));
            $this->mails->emailNotice($account->email);
        });

        return response()->json(['message' => $this->says('email.accepted')], 202);
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'required|string|max:20',
            'token' => 'required|string|max:200',
            'expires' => 'required',
            'signature' => 'required|string|max:128',
        ]);

        $generic = response()->json(['message' => $this->says('email.confirm_invalid')], 422);

        $account = ctype_digit($data['id']) ? AccountModel::find($data['id']) : null;

        if ($account === null || ! SignedLink::valid('email', $data['id'], $data['expires'], $data['signature'], $data['token'], SignedLink::accountState((string) $account->password, (string) $account->email))) {
            return $generic;
        }

        $change = DB::table('account_email_changes')->where('account_id', $account->getKey())->first();

        if ($change === null || ! hash_equals((string) $change->token_hash, hash('sha256', $data['token'])) || Carbon::parse($change->expires_at)->isPast()) {
            return $generic;
        }

        if ($this->accountOf((string) $change->new_email, true) !== null) {
            DB::table('account_email_changes')->where('account_id', $account->getKey())->delete();

            return $generic;
        }

        // SEC-ACC: the new address is written through the Account domain (changeEmail + the repository); losing a race for the address is the same generic answer.
        $domain = $this->accounts->findById((string) $account->getKey());
        $new = EmailAddress::tryFrom((string) $change->new_email);

        if ($domain === null || $new === null) {
            return $generic;
        }

        try {
            $domain->changeEmail($new, now()->toDateTimeImmutable());
            $this->accounts->save($domain);
        } catch (EmailAlreadyRegisteredException) {
            DB::table('account_email_changes')->where('account_id', $account->getKey())->delete();

            return $generic;
        }

        $account->refresh();
        DB::table('account_email_changes')->where('account_id', $account->getKey())->delete();

        // the browser that confirms keeps its login only if it already was this account's
        $current = Auth::guard('customer')->user();
        AccountSessionVersion::bump($account, $current instanceof AccountModel && $current->is($account) && $request->hasSession() ? $request->session() : null);

        Hook::fire('account.email_changed', (string) $account->getKey());

        // ACC-2: the NEW address is proven: its guest orders become hers (the old address's guest orders stay where they are)
        $this->attacher->attach($account);

        return response()->json(['message' => $this->says('email.confirmed')]);
    }
}
