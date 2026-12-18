<?php

namespace App\Http\Controllers\Api;

use App\Settings\StoreLocale;
use Closure;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Account\Security\PasswordPolicy;
use EasyCo\Values\EmailAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;

/**
 * ACC-1: what the account endpoints share. Every answer that could tell whether an address has an account goes through timeboxed() (the same minimum duration for
 * every path) and says() (the same text, in the store locale: an API request has no locale of its own).
 */
trait AccountApi
{
    protected function says(string $key): string
    {
        return (string) __('account.'.$key, [], app(StoreLocale::class)->current());
    }

    /** @template T @param  Closure(): T  $work @return T */
    protected function timeboxed(Closure $work): mixed
    {
        return app(Timebox::class)->call(static fn (): mixed => $work(), (int) config('auth.account_timebox_duration', 400_000));
    }

    /** the normal form of a typed address (trimmed, lower-case): the ONE form, EasyCo\Values\EmailAddress::normalise */
    protected function normalised(string $email): string
    {
        return EmailAddress::normalise($email);
    }

    /** the account of an address (a soft-deleted one only when asked: its email stays reserved by the unique index) */
    protected function accountOf(string $email, bool $withTrashed = false): ?AccountModel
    {
        $query = $withTrashed ? AccountModel::withTrashed() : AccountModel::query();

        return $query->where('email', $this->normalised($email))->first();
    }

    /**
     * @throws ValidationException the password breaks the rule (8-72 bytes, not the email, not a common one)
     */
    protected function assertAcceptablePassword(string $password, string $email, string $field = 'password'): void
    {
        $problem = PasswordPolicy::problem($password, $email);

        if ($problem !== null) {
            throw ValidationException::withMessages([$field => [$this->says('password.'.$problem)]]);
        }
    }

    /**
     * A fresh password-reset token for an account's address (`account_password_reset_tokens`: only its hash, one row per address, a new token replaces the old one).
     * Used by «forgot password» and (SEC-5a) by a registration with the address of an unverified account and another password.
     */
    protected function newPasswordResetToken(string $email): string
    {
        $token = Str::random(48);

        DB::table('account_password_reset_tokens')->upsert(
            [['email' => $email, 'token_hash' => hash('sha256', $token), 'created_at' => now()]],
            ['email'],
            ['token_hash', 'created_at'],
        );

        return $token;
    }

    /** counts one request of an address in `$name`'s hourly budget; true = over the budget (the caller answers the same generic answer and does nothing) */
    protected function overBudget(string $name, string $email, int $max = 3, int $decaySeconds = 3600): bool
    {
        $key = 'account.'.$name.'.'.hash('sha256', $this->normalised($email));

        if (RateLimiter::tooManyAttempts($key, $max)) {
            return true;
        }

        RateLimiter::hit($key, $decaySeconds);

        return false;
    }
}
