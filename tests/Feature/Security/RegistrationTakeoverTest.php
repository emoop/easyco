<?php

namespace Tests\Feature\Security;

use App\Mail\MailTemplates;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Account\Security\SignedLink;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Account\Concerns\DrivesAccountApi;
use Tests\Feature\Account\Concerns\MakesAccountOrders;
use Tests\TestCase;

/**
 * SEC-5a (rights review 2026-12-11, finding F1): no account takeover through registration / email verification.
 */
class RegistrationTakeoverTest extends TestCase
{
    use DrivesAccountApi;
    use MakesAccountOrders;
    use RefreshDatabase;

    private const VICTIM = 'victim-secret-4242';

    private const ATTACKER = 'attacker-secret-9191';

    protected function setUp(): void
    {
        parent::setUp();
        $this->driveAccountApi();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function register(string $email, string $password)
    {
        return $this->postJson('/api/account/register', ['email' => $email, 'password' => $password, 'password_confirmation' => $password]);
    }

    /**
     * ★ STEP 1, the attack of F1: the victim registers, the attacker registers the SAME address with another password, the victim clicks her FIRST link,
     * the attacker logs in with his password and reads the victim's guest orders. Refused: the attacker's login fails and the orders are the victim's.
     */
    public function test_step1_the_attacker_cannot_log_in_with_his_password_after_the_victim_verifies(): void
    {
        $order = $this->makeOrder('v@example.com');

        $this->register('v@example.com', self::VICTIM)->assertStatus(202);
        $victimLink = $this->linkParams($this->mails(MailTemplates::ACCOUNT_VERIFY, 'v@example.com')[0]);

        $this->register('v@example.com', self::ATTACKER)->assertStatus(202);

        // the victim clicks HER first link (SEC-5a.1: with her password)
        $this->postJson('/api/account/verify', $victimLink + ['password' => self::VICTIM])->assertStatus(200);
        $this->getJson('/api/account/me')->assertStatus(401);

        // the attacker tries his password: refused, and he sees no order
        $this->login('v@example.com', self::ATTACKER)->assertStatus(401);
        $this->getJson('/api/account/orders')->assertStatus(401);

        // the victim logs in with HER password and finds her guest order in the account
        $this->flushSession();
        $this->login('v@example.com', self::VICTIM)->assertStatus(200);
        $this->assertSame((string) AccountModel::first()->getKey(), $this->orderAccountId($order));
        $this->assertSame([$order], array_column($this->getJson('/api/account/orders')->assertStatus(200)->json('data'), 'number'));
    }

    /**
     * ★ the reverse order (pre-registration): the attacker registers the victim's address FIRST; the victim then registers with her own password. Nothing on the
     * account changes, and the victim does NOT get a verify link (it would activate the account under the attacker's password): she gets a reset link, which sets
     * HER password and verifies the email. The attacker's password is refused afterwards and the guest order is the victim's.
     */
    public function test_a_registration_after_an_attackers_one_gets_a_reset_link_that_gives_the_account_to_the_mailbox_owner(): void
    {
        $order = $this->makeOrder('v@example.com');

        $this->register('v@example.com', self::ATTACKER)->assertStatus(202);
        $before = AccountModel::first()->getAttributes();

        $this->register('v@example.com', self::VICTIM)->assertStatus(202);

        $this->assertSame($before, AccountModel::first()->getAttributes(), 'nothing on the account changed');
        $this->assertCount(1, $this->mails(MailTemplates::ACCOUNT_VERIFY, 'v@example.com'), 'only the first registration\'s verify link, none for the second');
        $reset = $this->mails(MailTemplates::ACCOUNT_PASSWORD_RESET, 'v@example.com');
        $this->assertCount(1, $reset);

        $this->postJson('/api/account/password/reset', ['email' => 'v@example.com', 'token' => $this->linkParams($reset[0])['token'], 'password' => self::VICTIM, 'password_confirmation' => self::VICTIM])->assertStatus(200);

        $this->assertNotNull(AccountModel::first()->email_verified_at);
        $this->login('v@example.com', self::ATTACKER)->assertStatus(401);
        $this->login('v@example.com', self::VICTIM)->assertStatus(200);
        $this->assertSame((string) AccountModel::first()->getKey(), $this->orderAccountId($order));
    }

    /** ★ re-registration changes NOTHING, verified or not, same password or not; every answer is the answer of a new registration; each gets its mail */
    public function test_re_registration_changes_nothing_and_answers_exactly_like_a_new_registration(): void
    {
        $verified = $this->verifiedAccount('verified@example.com');
        $pending = $this->unverifiedAccount('pending@example.com');
        $other = $this->unverifiedAccount('other@example.com');
        $deleted = $this->verifiedAccount('deleted@example.com');
        $deleted->delete();
        $rows = fn (): array => DB::table('accounts')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $before = $rows();

        $answers = [
            $this->register('new@example.com', $this->strong),
            $this->register('verified@example.com', 'someone-elses-pass-9'),
            $this->register('pending@example.com', $this->strong),          // the account's own password
            $this->register('other@example.com', 'someone-elses-pass-9'),   // another password
            $this->register('deleted@example.com', 'someone-elses-pass-9'),
        ];

        foreach ($answers as $answer) {
            $answer->assertStatus(202);
            $this->assertSame($answers[0]->getContent(), $answer->getContent());
        }

        $after = $rows();
        array_pop($after);                                                   // the row of new@example.com
        $this->assertSame($before, $after, 'not one column of an existing account changed');

        $this->assertCount(1, $this->mails(MailTemplates::ACCOUNT_ALREADY_REGISTERED, 'verified@example.com'));
        $this->assertCount(1, $this->mails(MailTemplates::ACCOUNT_VERIFY, 'pending@example.com'));
        $this->assertCount(0, $this->mails(MailTemplates::ACCOUNT_PASSWORD_RESET, 'pending@example.com'));
        $this->assertCount(0, $this->mails(MailTemplates::ACCOUNT_VERIFY, 'other@example.com'));
        $this->assertCount(1, $this->mails(MailTemplates::ACCOUNT_PASSWORD_RESET, 'other@example.com'));
        $this->assertCount(0, $this->mails(null, 'deleted@example.com'));

        // the verify link of the same-password re-registration works (the person who lost the first mail)
        $this->postJson('/api/account/verify', $this->linkParams($this->mails(MailTemplates::ACCOUNT_VERIFY, 'pending@example.com')[0]) + ['password' => $this->strong])->assertStatus(200); // SEC-5a.1
        $this->assertNotNull($pending->fresh()->email_verified_at);
        $this->assertNull($other->fresh()->email_verified_at);
        $this->assertSame((string) $verified->password, (string) $verified->fresh()->password);
    }

    /** no timing difference beyond today's: every path of a registration does exactly ONE bcrypt operation (a hash or a check), the Timebox covers the rest */
    public function test_every_registration_path_does_exactly_one_password_hash_operation(): void
    {
        $this->verifiedAccount('verified@example.com');
        $this->unverifiedAccount('pending@example.com');
        $this->verifiedAccount('deleted@example.com')->delete();

        $counter = new class(Hash::getFacadeRoot()) implements Hasher
        {
            public int $operations = 0;

            public function __construct(private readonly Hasher $inner) {}

            public function info($hashedValue)
            {
                return $this->inner->info($hashedValue);
            }

            public function make($value, array $options = [])
            {
                $this->operations++;

                return $this->inner->make($value, $options);
            }

            public function check($value, $hashedValue, array $options = [])
            {
                $this->operations++;

                return $this->inner->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = [])
            {
                return $this->inner->needsRehash($hashedValue, $options);
            }
        };
        Hash::swap($counter);

        foreach (['new@example.com' => $this->strong, 'verified@example.com' => 'x-other-pass-77', 'pending@example.com' => $this->strong, 'PENDING@example.com' => 'x-other-pass-77', 'deleted@example.com' => 'x-other-pass-77'] as $email => $password) {
            $counter->operations = 0;
            $this->register($email, $password)->assertStatus(202);
            $this->assertSame(1, $counter->operations, $email.' with '.$password);
        }
    }

    /** ★ a verify link made before the password or the email changed verifies nothing; a link made after works */
    public function test_a_link_made_before_a_password_or_email_change_is_the_generic_422(): void
    {
        $this->register('v@example.com', self::VICTIM)->assertStatus(202);
        $old = $this->linkParams($this->mails(MailTemplates::ACCOUNT_VERIFY, 'v@example.com')[0]);
        $account = AccountModel::first();

        // the password hash changes (as a reset would change it; a reset also verifies, so the hash is changed directly here to test the binding alone)
        $account->forceFill(['password' => Hash::make('another-secret-5151')])->save();
        // SEC-5a.1: even with the CURRENT password the stale link is the generic 422
        $this->postJson('/api/account/verify', $old + ['password' => 'another-secret-5151'])->assertStatus(422)->assertExactJson(['message' => 'The link is invalid or has expired.']);
        $this->assertNull($account->fresh()->email_verified_at);

        // a link made NOW (the resend) is bound to the current state and works; the earlier one still does not
        $this->postJson('/api/account/verify/resend', ['email' => 'v@example.com'])->assertStatus(202);
        $fresh = $this->linkParams($this->mails(MailTemplates::ACCOUNT_VERIFY, 'v@example.com')[1]);

        // the email changes: the fresh link dies too
        DB::table('accounts')->where('id', $account->getKey())->update(['email' => 'w@example.com']);
        $this->postJson('/api/account/verify', $fresh + ['password' => 'another-secret-5151'])->assertStatus(422);
        DB::table('accounts')->where('id', $account->getKey())->update(['email' => 'v@example.com']);

        $this->postJson('/api/account/verify', $old + ['password' => 'another-secret-5151'])->assertStatus(422);
        $this->postJson('/api/account/verify', $fresh + ['password' => 'another-secret-5151'])->assertJsonMissingPath('code')->assertStatus(200);
        // used (SEC-5a.1: the friendly «already confirmed», which changes nothing)
        $this->postJson('/api/account/verify', $fresh)->assertStatus(200)->assertJsonPath('code', 'already_verified');

        // no hash, no fingerprint in the link: id, expires, signature only
        $this->assertSame(['id', 'expires', 'signature'], array_keys($fresh));
        $this->assertStringNotContainsString(SignedLink::accountState((string) $account->fresh()->password, 'v@example.com'), (string) $this->mails(MailTemplates::ACCOUNT_VERIFY, 'v@example.com')[1]->links['action_link']['url']);
    }

    /** ★ the genuine flow: register → verify WITH the password → log in → the guest orders are in the account; a second click is «already confirmed»; no login */
    public function test_the_genuine_flow_still_works_and_the_link_is_used_once(): void
    {
        $order = $this->makeOrder('buyer@example.com');
        $elsewhere = $this->makeOrder('else@example.com');

        $this->register('buyer@example.com', self::VICTIM)->assertStatus(202);
        $link = $this->linkParams($this->mails(MailTemplates::ACCOUNT_VERIFY, 'buyer@example.com')[0]);

        $this->postJson('/api/account/verify', $link + ['password' => self::VICTIM])->assertStatus(200)->assertExactJson(['message' => 'Your email is confirmed. You can log in now.']);
        $this->getJson('/api/account/me')->assertStatus(401);
        $this->postJson('/api/account/verify', $link)->assertStatus(200)->assertJsonPath('code', 'already_verified');

        $this->login('buyer@example.com', self::VICTIM)->assertStatus(200);
        $this->assertSame((string) AccountModel::first()->getKey(), $this->orderAccountId($order));
        $this->assertNull($this->orderAccountId($elsewhere));
        $this->assertSame([$order], array_column($this->getJson('/api/account/orders')->assertStatus(200)->json('data'), 'number'));
    }

    /** SEC-4a.1 still holds at verification: an order that has an order_attach_requests row (here: of the account that had this address before) is not taken */
    public function test_verification_does_not_take_an_order_with_an_attach_request_row(): void
    {
        $previous = $this->verifiedAccount('previous@example.com');
        $order = $this->makeOrder('v@example.com');
        DB::table('order_attach_requests')->insert(['order_id' => $order, 'account_id' => $previous->getKey(), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $free = $this->makeOrder('v@example.com');

        $this->register('v@example.com', self::VICTIM)->assertStatus(202);
        $this->postJson('/api/account/verify', $this->linkParams($this->mails(MailTemplates::ACCOUNT_VERIFY, 'v@example.com')[0]) + ['password' => self::VICTIM])->assertStatus(200); // SEC-5a.1

        $this->assertNull($this->orderAccountId($order));
        $this->assertSame((string) AccountModel::query()->where('email', 'v@example.com')->value('id'), $this->orderAccountId($free));
    }

    /**
     * ★ email change: the current password is required; the new address is the account's only after its link is clicked (no login with it before); the old address
     * gets a notice; and (SEC-5a) a password change between the request and the click kills the link.
     */
    public function test_an_email_change_needs_the_password_and_the_new_address_link_and_dies_with_a_password_change(): void
    {
        $account = $this->verifiedAccount('old@example.com');
        $this->login('old@example.com')->assertStatus(200);

        $this->postJson('/api/account/email', ['current_password' => 'wrong-password-1', 'email' => 'new@example.com'])->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->assertCount(0, $this->mails(MailTemplates::ACCOUNT_EMAIL_CONFIRM));

        $this->postJson('/api/account/email', ['current_password' => $this->strong, 'email' => 'new@example.com'])->assertStatus(202);
        $confirm = $this->mails(MailTemplates::ACCOUNT_EMAIL_CONFIRM, 'new@example.com');
        $this->assertCount(1, $confirm);
        $this->assertCount(1, $this->mails(MailTemplates::ACCOUNT_EMAIL_NOTICE, 'old@example.com'));
        $this->assertSame('old@example.com', $account->fresh()->email);

        // the pending address is not a login
        $this->flushSession();
        $this->login('new@example.com')->assertStatus(401);

        // the owner changes the password (e.g. takes the account back): the pending change can no longer be confirmed
        $this->login('old@example.com')->assertStatus(200);
        $this->putJson('/api/account/password', ['current_password' => $this->strong, 'password' => 'brand-new-secret-31', 'password_confirmation' => 'brand-new-secret-31'])->assertStatus(200);
        $this->postJson('/api/account/email/confirm', $this->linkParams($confirm[0]))->assertStatus(422);
        $this->assertSame('old@example.com', $account->fresh()->email);

        // a new request after the change works
        $this->postJson('/api/account/email', ['current_password' => 'brand-new-secret-31', 'email' => 'new@example.com'])->assertStatus(202);
        $this->postJson('/api/account/email/confirm', $this->linkParams($this->mails(MailTemplates::ACCOUNT_EMAIL_CONFIRM, 'new@example.com')[1]))->assertStatus(200);
        $this->assertSame('new@example.com', $account->fresh()->email);
    }

    // ---- SEC-5a.1: verifying needs the mailbox AND the password ---------------------------------------------------------------------------------------

    /**
     * ★ the path SEC-5a left open: the attacker registers the victim's address; the victim clicks the UNSOLICITED link (or asks for a new one with «resend»)
     * without knowing the attacker's password. Nothing is verified, nothing is attached, the attacker still cannot log in (403 unverified).
     */
    public function test_the_victim_clicking_the_unsolicited_link_without_the_attackers_password_verifies_nothing(): void
    {
        $order = $this->makeOrder('v@example.com');
        $verified = [];
        \EasyCo\Extensibility\Hook::action('account.verified', function (...$args) use (&$verified): void {
            $verified[] = $args;
        });

        $this->register('v@example.com', self::ATTACKER)->assertStatus(202);
        $unsolicited = $this->linkParams($this->mails(MailTemplates::ACCOUNT_VERIFY, 'v@example.com')[0]);
        $before = AccountModel::first()->getAttributes();

        // no password: a field error, the form stays
        $this->postJson('/api/account/verify', $unsolicited)->assertStatus(422)->assertJsonPath('code', 'password_required')->assertJsonValidationErrors('password');
        // her own password (she never registered: whatever she types is not the attacker's)
        $this->postJson('/api/account/verify', $unsolicited + ['password' => self::VICTIM])->assertStatus(422)
            ->assertExactJson(['message' => 'The password is not correct. If you forgot it, use «Forgot password».', 'code' => 'password_wrong', 'errors' => ['password' => ['The password is not correct. If you forgot it, use «Forgot password».']]]);

        // «resend» on the attacker's account: a new link, the same refusal
        $this->postJson('/api/account/verify/resend', ['email' => 'v@example.com'])->assertStatus(202);
        $resent = $this->linkParams($this->mails(MailTemplates::ACCOUNT_VERIFY, 'v@example.com')[1]);
        $this->postJson('/api/account/verify', $resent + ['password' => self::VICTIM])->assertStatus(422)->assertJsonPath('code', 'password_wrong');

        $this->assertSame($before, AccountModel::first()->getAttributes(), 'nothing changed: still unverified');
        $this->assertNull($this->orderAccountId($order), 'nothing attached');
        $this->assertSame([], $verified, 'no hook');
        $this->getJson('/api/account/me')->assertStatus(401);
        $this->login('v@example.com', self::ATTACKER)->assertStatus(403)->assertJsonPath('code', 'email_unverified');
    }

    /** ★ a wrong password is counted by the CUSTOMER login lockout (block mode): the lock also refuses the right password, here and at the login; nothing changes */
    public function test_a_wrong_password_is_counted_by_the_customer_login_lockout_and_changes_nothing(): void
    {
        $this->assertTrue(\App\Security\SecurityMode::blocks(), 'block mode (DrivesAccountApi)');
        $order = $this->makeOrder('v@example.com');
        $this->register('v@example.com', self::VICTIM)->assertStatus(202);
        $link = $this->linkParams($this->mails(MailTemplates::ACCOUNT_VERIFY, 'v@example.com')[0]);
        $before = AccountModel::first()->getAttributes();
        $lockout = app(\App\Security\Lockout\CustomerLoginLockout::class);

        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/account/verify', $link + ['password' => 'wrong-guess-'.$i.'-xyz'])->assertStatus(422)->assertJsonPath('code', 'password_wrong');
        }
        $this->assertGreaterThan(0, $lockout->lockedFor('v@example.com', '127.0.0.1'), 'the 5th failure starts the first lock');

        // locked: even the RIGHT password gets the wrong-password answer, unread; the login of the same pair is locked too (one counter)
        $this->postJson('/api/account/verify', $link + ['password' => self::VICTIM])->assertStatus(422)->assertJsonPath('code', 'password_wrong');
        $this->login('v@example.com', self::VICTIM)->assertStatus(401);
        $this->assertSame($before, AccountModel::first()->getAttributes(), 'nothing changed');
        $this->assertNull($this->orderAccountId($order));

        // after the lock: the right password verifies, attaches, and resets the counter
        $this->travel(6)->minutes();
        $this->postJson('/api/account/verify', $link + ['password' => self::VICTIM])->assertStatus(200);
        $this->assertNotNull(AccountModel::first()->email_verified_at);
        $this->assertSame((string) AccountModel::first()->getKey(), $this->orderAccountId($order));
        $this->assertSame(0, $lockout->lockedFor('v@example.com', '127.0.0.1'));
        $this->getJson('/api/account/me')->assertStatus(401);   // still no login
    }

    /** ★ a valid link of an ALREADY verified account: the friendly 200 without a password, no hook, no attach (a guest order placed since stays a guest order) */
    public function test_an_already_verified_link_is_a_friendly_200_without_hook_or_attach(): void
    {
        $this->register('v@example.com', self::VICTIM)->assertStatus(202);
        $link = $this->linkParams($this->mails(MailTemplates::ACCOUNT_VERIFY, 'v@example.com')[0]);
        $this->postJson('/api/account/verify', $link + ['password' => self::VICTIM])->assertStatus(200);

        $fired = [];
        \EasyCo\Extensibility\Hook::action('account.verified', function (...$args) use (&$fired): void {
            $fired[] = $args;
        });
        $later = $this->makeOrder('v@example.com');
        $before = AccountModel::first()->getAttributes();

        $this->postJson('/api/account/verify', $link)->assertStatus(200)->assertExactJson(['message' => 'Your email is already confirmed. You can log in.', 'code' => 'already_verified']);
        $this->postJson('/api/account/verify', $link + ['password' => 'anything-at-all-1'])->assertStatus(200)->assertJsonPath('code', 'already_verified');

        $this->assertSame([], $fired);
        $this->assertNull($this->orderAccountId($later));
        $this->assertSame($before, AccountModel::first()->getAttributes());
        $this->getJson('/api/account/me')->assertStatus(401);

        // tampered / expired stay the generic 422 for a verified account too
        $this->postJson('/api/account/verify', ['signature' => 'x'.$link['signature']] + $link)->assertStatus(422)->assertExactJson(['message' => 'The link is invalid or has expired.']);
        $this->travel(25)->hours();
        $this->postJson('/api/account/verify', $link)->assertStatus(422);
    }

    /** the page: a password field and «Confirm», the intro with the prune age, the forgot link; a GET verifies nothing; the bg texts are the owner's */
    public function test_the_verify_page_asks_for_the_password(): void
    {
        $account = $this->unverifiedAccount('pending@example.com');
        $params = SignedLink::params('verify', (string) $account->getKey(), 3600, null, SignedLink::accountState((string) $account->password, 'pending@example.com'));
        $days = \App\Console\Commands\PruneUnverifiedAccounts::AFTER_DAYS;

        $html = (string) $this->get('/account/verify?'.http_build_query($params))->assertOk()->getContent();

        $this->assertStringContainsString('name="password" type="password" autocomplete="current-password"', $html);
        $this->assertStringContainsString('>Confirm</button>', $html);
        $this->assertStringContainsString(e(__('account_pages.verify_intro', ['days' => $days])), $html);
        $this->assertStringContainsString('after '.$days.' days', $html);
        $this->assertStringContainsString('href="/account/forgot"', $html);
        $this->assertNull($account->fresh()->email_verified_at);

        $this->assertSame('Въведи паролата, с която се регистрира. Ако профилът не е твой, не прави нищо: ще бъде изтрит след 7 дни.', __('account_pages.verify_intro', ['days' => $days], 'bg'));
        $this->assertSame('Имейлът вече е потвърден. Можеш да влезеш.', __('account_pages.js.verify_already', [], 'bg'));
        $this->assertSame('Паролата не е вярна. Ако не я помниш, използвай «Забравена парола».', __('account_pages.js.verify_password_wrong', [], 'bg'));
        $this->assertSame('Потвърди', __('account_pages.verify_button', [], 'bg'));
        $this->assertSame('Паролата не е вярна. Ако сте я забравили, използвайте «Забравена парола».', __('account.verify.password_wrong', [], 'bg'));
        $this->assertSame('Имейлът вече е потвърден. Можете да влезете.', __('account.verify.already', [], 'bg'));
    }

    /** the mails: the verify mail says «do nothing, deleted after N days» (N = the prune age); a re-registration's reset mail says «finish your registration» */
    public function test_the_verify_mail_names_the_prune_age_and_the_registration_reset_mail_has_its_own_intro(): void
    {
        $days = \App\Console\Commands\PruneUnverifiedAccounts::AFTER_DAYS;
        $this->assertStringContainsString('ще бъде изтрит след '.$days.' дни', (string) file_get_contents(resource_path('mail/bg/account.verify.md')));
        $this->assertStringContainsString('deleted after '.$days.' days', (string) file_get_contents(resource_path('mail/en/account.verify.md')));

        $this->unverifiedAccount('pending@example.com');
        $this->register('pending@example.com', 'another-pass-77x')->assertStatus(202);
        $this->postJson('/api/account/password/forgot', ['email' => 'pending@example.com'])->assertStatus(202);
        [$registration, $forgot] = $this->mails(MailTemplates::ACCOUNT_PASSWORD_RESET, 'pending@example.com');
        $this->assertStringStartsWith('you have started a registration at ', $registration->scalars['intro']);
        $this->assertStringEndsWith('with this email. Set a password to finish it.', $registration->scalars['intro']);
        $this->assertStringStartsWith('we received a request for a new password for your account at ', $forgot->scalars['intro']);

        // really rendered (the queued job runs): the intro is in the body, the forgot sentence is not
        \Illuminate\Support\Facades\Queue::fake()->except(\App\Mail\SendAccountMailJob::class);
        \Illuminate\Support\Facades\Mail::fake();
        $this->register('other@example.com', $this->strong)->assertStatus(202);   // creates it
        $this->register('other@example.com', 'another-pass-77x')->assertStatus(202);

        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\RenderedMailable::class, function (\App\Mail\RenderedMailable $mail): bool {
            $html = $mail->render();

            return $mail->hasTo('other@example.com') && str_contains($html, 'you have started a registration at') && ! str_contains($html, 'we received a request for a new password');
        });
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\RenderedMailable::class, fn (\App\Mail\RenderedMailable $mail): bool => $mail->hasTo('other@example.com') && str_contains($mail->render(), 'deleted after '.\App\Console\Commands\PruneUnverifiedAccounts::AFTER_DAYS.' days'));
    }
}
