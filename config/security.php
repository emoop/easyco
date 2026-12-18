<?php

/*
| P8d: the app-side protection (packages/EasyCo/documents/security-p8d.md).
|
| `mode` is the ONE switch of every new BLOCKING rule of this package (login lockouts, honeypots): `block` blocks, `log` only logs what the rule WOULD have blocked.
| Default `block` (SEC-5e); anything but the exact word `log` blocks. "Safe mode" for recovery = set SECURITY_MODE=log explicitly. The older limiters (filtered
| category / search limits, the API limiters, Filament's own login throttle) are NOT governed by it.
*/
return [
    'mode' => env('SECURITY_MODE', 'block'),

    'lockout' => [
        // PER (ACCOUNT, IP): failed credential submits per step; the lock lasts `locks[step]` seconds: 5 min, then 30 min, then 24 h (and stays at 24 h)
        'failures_per_step' => 5,
        'locks' => [300, 1800, 86400],
        // the counter decays this long after the LAST failure
        'decay' => 86400,

        // PER ACCOUNT (SEC-5e), beside the pair counter above: failed credential submits for one account from ANY address, so guesses spread over many addresses
        // still add up. 20 failures per step (the same number the alarm below uses); the lock lasts 10 min, then 1 h, then 24 h (and stays at 24 h). Staff and customers alike.
        'account' => [
            'failures_per_step' => 20,
            'locks' => [600, 3600, 86400],
            'decay' => 86400,
        ],
    ],

    // the account-wide alarm (never blocks): this many failed submits for one account, from any IP, inside the window
    'alarm' => [
        'failures' => 20,
        'window' => 3600,
        'mail_every' => 3600,
        // at most this many alarm mails per hour in TOTAL (all accounts); the rest is only logged
        'max_mails_per_hour' => 3,
    ],

    'honeypot' => [
        'field' => 'ec_hp',
    ],

    'trap' => [
        'path' => '/__ec/trap',
    ],

    'livewire_per_minute' => 300,

    // courier label views per member of staff per minute (the `voucher-label` limiter)
    'voucher_label_per_minute' => 20,

    'csp_report' => [
        'max_bytes' => 8192,
        'per_minute' => 30,
    ],
];
