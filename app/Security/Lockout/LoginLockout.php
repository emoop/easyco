<?php

namespace App\Security\Lockout;

use App\Security\SecurityMode;
use EasyCo\Values\EmailAddress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * P8d, generalised in ACC-1: the login lockout, keyed by SCOPE (`admin` / `customer`) + the normalised email + IP.
 *
 * COUNTED on failed credential submits only, KEYED by account (the normalised email) + IP: an attacker cannot lock the real owner out from his own IP. Every
 * `failures_per_step` (5) failures start a lock: the 1st 5 min, the 2nd 30 min, the 3rd and later 24 h. A submit that arrives during a lock is refused BEFORE the
 * credentials are looked at and is NOT counted. The counter decays `decay` (24 h) after the LAST failure; a success resets it. The same steps for both scopes
 * (config/security.php `lockout`); a scope never sees the other's counters.
 *
 * A SECOND COUNTER BESIDE THE PAIR ONE (SEC-5e): per ACCOUNT alone, from any address (`lockout.account.*`: 20 failures per step, locks of 10 min, 1 h, 24 h). The pair
 * counter stops one address from guessing; the account counter stops guesses spread over many addresses from adding up to nothing. A submit is refused while EITHER is
 * locked. Both are keyed by the normalised email whether or not an account has that email, and a locked answer is the wrong-password answer, so neither the lock nor its
 * absence says that the account exists. The password-reset path does not go through the lockout, so a locked owner can always choose a new password.
 *
 * The answer while locked is decided by the login (the same generic message as a wrong password). The state lives in the cache only (no table); the email is
 * never stored or logged raw: its sha256 is the key and the log field. The account-wide ALARM mail belongs to the admin scope only (AdminLoginLockout::failed()).
 */
class LoginLockout
{
    /** a scope whose key is already the account (the own-password check: the staff id) has no second counter to add */
    protected const COUNTS_PER_ACCOUNT = true;

    public function __construct(
        protected readonly string $scope,
    ) {
    }

    public static function normalise(string $email): string
    {
        return EmailAddress::normalise($email);
    }

    public static function hash(string $email): string
    {
        return hash('sha256', self::normalise($email));
    }

    public function scope(): string
    {
        return $this->scope;
    }

    /** the SecurityMode rule name of this scope: `admin_login_lockout` / `customer_login_lockout` */
    public function rule(): string
    {
        return $this->scope.'_login_lockout';
    }

    private function key(string $email, string $ip): string
    {
        return 'security.lockout.'.($this->scope === 'admin' ? '' : $this->scope.'.').self::hash($email).'.'.hash('sha256', $ip);
    }

    private function accountKey(string $email): string
    {
        return 'security.lockout.account.'.$this->scope.'.'.self::hash($email);
    }

    /** @return int the seconds the (account, IP) pair, or the account itself from any address, is still locked for; 0 = not locked */
    public function lockedFor(string $email, string $ip): int
    {
        $until = $this->lockUntil($this->key($email, $ip));

        if (static::COUNTS_PER_ACCOUNT) {
            $until = max($until, $this->lockUntil($this->accountKey($email)));
        }

        return max(0, $until - now()->getTimestamp());
    }

    private function lockUntil(string $key): int
    {
        $state = Cache::get($key);

        return is_array($state) ? (int) ($state['until'] ?? 0) : 0;
    }

    /** a failed credential submit: counts (the pair and the account) and may start a lock */
    public function recordFailure(string $email, string $ip): void
    {
        $this->count($this->key($email, $ip), 'security.lockout', [5, [300, 1800, 86400]], $email, $ip, 'pair');

        if (static::COUNTS_PER_ACCOUNT) {
            $this->count($this->accountKey($email), 'security.lockout.account', [20, [600, 3600, 86400]], $email, $ip, 'account');
        }

        $this->failed($email);
    }

    /**
     * @param  array{0: int, 1: list<int>}  $defaults  the steps used when the configuration does not say
     */
    private function count(string $key, string $config, array $defaults, string $email, string $ip, string $counter): void
    {
        $state = Cache::get($key);
        $state = is_array($state) ? $state : ['failures' => 0, 'until' => 0];
        $state['failures'] = (int) $state['failures'] + 1;

        $perStep = max(1, (int) config($config.'.failures_per_step', $defaults[0]));

        if ($state['failures'] % $perStep === 0) {
            $step = intdiv($state['failures'], $perStep);
            $locks = array_values((array) config($config.'.locks', $defaults[1]));
            $seconds = (int) $locks[min($step, count($locks)) - 1];
            $state['until'] = now()->getTimestamp() + $seconds;

            // every lock is logged (the email hashed), in both modes: `log` mode only decides whether the lock is ENFORCED
            Log::warning(ucfirst($this->scope).' login locked.', ['email_hash' => self::hash($email), 'ip' => $ip, 'counter' => $counter, 'step' => $step, 'seconds' => $seconds, 'enforced' => SecurityMode::blocks()]);
        }

        // the counter decays 24 h after the LAST failure (the TTL restarts on every failure)
        Cache::put($key, $state, (int) config($config.'.decay', 86400));
    }

    public function recordSuccess(string $email, string $ip): void
    {
        Cache::forget($this->key($email, $ip));

        if (static::COUNTS_PER_ACCOUNT) {
            Cache::forget($this->accountKey($email));
        }
    }

    /** a hook after every counted failure: the admin scope feeds its account-wide alarm here, the customer scope does nothing */
    protected function failed(string $email): void
    {
    }
}
