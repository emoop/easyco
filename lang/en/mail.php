<?php

/*
 * Mail strings (mail-design.md, stage M1): the labels of the blocks inside the order-confirmation mail
 * and the "Payment: bank transfer" settings page. The wording of the mail itself lives in
 * resources/mail/{locale}/*.md. bg/en are kept together (tests/Feature/Mail/MailLangParityTest.php).
 */
return [

    'order' => [
        'lines' => [
            'product' => 'Product',
            'quantity' => 'Qty',
            'unit_price' => 'Price',
            'line_total' => 'Total',
            'sku' => 'SKU',
        ],
        'totals' => [
            'subtotal' => 'Subtotal',
            'discount' => 'Discount',
            'discount_with_code' => 'Discount (:code)',
            'shipping' => 'Shipping',
            'shipping_named' => 'Shipping (:method)',
            'shipping_free' => 'Free',
            'total' => 'Total',
        ],
        'delivery' => [
            'heading' => 'Delivery',
            'method' => 'Delivery method',
            'recipient' => 'Recipient',
            'address' => 'Address',
            'pickup_point' => 'Pick-up point',
            'courier' => 'Courier',
            'reference' => 'Point code',
            'note' => 'Your note',
        ],
    ],

    'payment' => [
        'methods' => [
            'bank_transfer' => 'Bank transfer',
            'cash_on_delivery' => 'Cash on delivery',
        ],
        'unknown' => 'To be confirmed',
        'cash_on_delivery_due' => 'Amount to pay on delivery: :amount',
    ],

    'bank_transfer' => [
        'heading' => 'Pay by bank transfer',
        'holder' => 'Account holder',
        'bank' => 'Bank',
        'iban' => 'IBAN',
        'bic' => 'BIC',
        'reason' => 'Reason for payment',
        'reason_value' => 'Order :number',
        'amount' => 'Amount',
        'deadline' => 'Please pay within :days day(s) of the order date.',
        'iban_invalid' => 'Enter a valid IBAN, for example BG80BNBG96611020345678.',
        'bic_invalid' => 'Enter a valid BIC of 8 or 11 characters, for example BNBGBGSD.',
    ],

    'bank_transfer_page' => [
        'navigation_label' => 'Payment: bank transfer',
        'title' => 'Payment: bank transfer',
        'help' => 'These details are shown in the order confirmation email for orders paid by bank transfer. While both the IBAN and the instructions are empty, the confirmation email will not contain payment details.',
        'account_holder' => 'Account holder',
        'bank_name' => 'Bank name',
        'iban' => 'IBAN',
        'iban_help' => 'Spaces are ignored. The number is checked for a valid format.',
        'bic' => 'BIC / SWIFT',
        'deadline_days' => 'Payment deadline (days)',
        'deadline_help' => 'Optional, 1 to 60. Leave empty for no deadline sentence.',
        'instructions' => 'Instructions',
        'instructions_help' => 'Free text shown below the details, up to 1000 characters. Plain text only.',
        'save_label' => 'Save',
        'saved_notification' => 'Payment details saved',
    ],

    // Stage M2: the "Mail" settings page (transport, sender identities, test email, DNS check, queue health).
    'page' => [
        'navigation_label' => 'Mail',
        'title' => 'Mail',
        'intro' => 'How the shop sends email: order confirmations and, later, other messages. Nothing on this page can stop a customer from ordering.',
        'section_status' => 'Current state',
        'section_transport' => 'How mail is sent',
        'section_sender' => 'Sender',
        'section_test' => 'Test email',
        'section_dns' => 'Check DNS',
        'section_queue' => 'Sending queue',
        'save_label' => 'Save',
        'saved_notification' => 'Mail settings saved',
        'section_check' => 'Setup check',
    ],

    'transport' => [
        'label' => 'Mail service',
        'help' => 'Choose your provider and paste its key. SMTP and the server setting are under "More".',
        'brevo' => 'Brevo',
        'mailersend' => 'MailerSend',
        'env' => 'Server setting (.env)',
        'smtp' => 'SMTP',
        'more' => 'More',
        'use_smtp' => 'Send through SMTP',
        'use_env' => 'Keep the server setting (.env)',
    ],

    'smtp' => [
        'host' => 'SMTP server',
        'host_help' => 'For example smtp-relay.example.com. Letters, digits, dots and hyphens only.',
        'port' => 'Port',
        'encryption' => 'Encryption',
        'encryption_tls' => 'TLS (STARTTLS, usually port 587)',
        'encryption_ssl' => 'SSL (usually port 465)',
        'encryption_none' => 'None (not recommended)',
        'username' => 'Username',
        'password' => 'Password',
    ],

    // MAIL-1: the HTTPS-API providers and their secret keys
    'brevo' => [
        'where' => 'Brevo → SMTP & API → API Keys',
        'hint' => 'You need an API key, not an SMTP key.',
    ],

    'mailersend' => [
        'where' => 'MailerSend → Developer Tools → API tokens',
        'hint' => 'A "Sending access" key is enough; with "Full access" the check can see the domain too. Give the key no expiry: otherwise it expires after 24 hours.',
    ],

    'secret' => [
        'api_key' => 'API key',
        'find' => 'Where to find the key:',
        'key' => [
            'saved' => '•••••••• (saved)',
            'help_saved' => 'A key is saved and is never shown. Leave this empty to keep it, or type a new one to replace it.',
            'help_none' => 'The key is stored encrypted and is never shown again after saving.',
            'help_unreadable' => 'The saved key can no longer be read (the application key changed). Enter it again and save.',
            'remove' => 'Remove saved key',
            'remove_confirm' => 'The saved key will be deleted. Sending will fail until you enter a new one.',
            'removed' => 'The saved key was removed',
        ],
        'password' => [
            'saved' => '•••••••• (saved)',
            'help_saved' => 'A password is saved and is never shown. Leave this empty to keep it, or type a new one to replace it.',
            'help_none' => 'The password is stored encrypted and is never shown again after saving.',
            'help_unreadable' => 'The saved password can no longer be read (the application key changed). Re-enter the password and save.',
            'remove' => 'Remove saved password',
            'remove_confirm' => 'The saved password will be deleted. Sending will fail until you enter a new one.',
            'removed' => 'The saved password was removed',
        ],
    ],

    'errors' => [
        'key_missing' => 'No key of :provider is saved. Enter it and save.',
        'secret_unreadable_key' => 'The stored mail key cannot be read; enter it again.',
        'secret_unreadable_password' => 'The stored mail password cannot be read; enter it again.',
    ],

    // MAIL-1: the check on save (App\Mail\Check\MailSetupCheck). Lines of the checklist and the reasons that stop a save.
    'check' => [
        'at' => 'Last check: :time',
        'again' => 'Check again',
        'none' => 'Not checked yet. Press "Save" or "Check again".',
        'saved_failed' => 'Nothing was saved',

        'key_missing' => 'Enter the key of :provider.',
        'key_rejected' => ':provider did not accept the key. Copy it again from :where.',
        'unreachable' => 'Could not connect to :provider. Check the internet connection of the server.',
        'provider_error' => ':provider answered with an error (code :status), so the key could not be checked. Try again shortly.',
        'brevo_ip' => 'Brevo refuses requests from the IP address of the server. In Brevo → Security → Authorised IPs add the address, or turn off blocking of unknown IP addresses.',
        'configuration' => ':reason',
        'smtp_port_blocked' => 'The server cannot connect on port :port. The hosting may block it. Try port 2525 if your provider supports it, or use a provider with a key.',
        'smtp_unreachable' => 'Could not connect to the SMTP server :host, port :port. Check the address and the port.',
        'smtp_auth' => 'The SMTP server did not accept the username or the password. Copy them again from your mail provider.',
        'smtp_tls' => 'The encrypted (TLS) connection to the SMTP server failed. Check the port and the encryption.',
        'smtp_refused' => 'The SMTP server refused the connection: :reason',

        'delivery_through' => 'Email leaves through :provider.',
        'delivery_server' => 'Email leaves through the server setting (":mailer").',
        'delivery_recorded' => 'Email does not leave the server: it is only recorded (the server setting is ":mailer"). Choose a provider and enter its key.',
        'delivery_sandbox' => 'Email does not leave the server: it is only recorded (the Mailpit test mailbox is on, EASYCO_MAIL_SANDBOX). Turn it off on a real shop.',

        'sender_placeholder' => 'No sender address is set, so email goes out from :address. Enter an address on your own domain under "Sender".',
        'sender_verified' => 'The sender :address is verified at :provider.',
        'sender_unverified' => 'Verify the sender :address at :provider.',
        'sender_unknown' => 'Could not check whether :address is verified at :provider. Check it in the panel of :provider.',
        'sender_sending_only' => 'The key only allows sending, so :address could not be checked. Check at :provider that the domain is verified.',

        'spf_ok' => 'The SPF record of :domain is set.',
        'spf_missing' => 'Email may land in spam: the SPF of :domain lacks include::include. Add a TXT record on :domain: "v=spf1 include::include ~all". If there is an SPF record already, do not add a second one: put "include::include" into it.',
        'spf_missing_unknown' => 'Email may land in spam: :domain has no SPF record. Add the SPF TXT record :provider shows for the domain.',
        'dkim_ok' => 'The DKIM record of :domain is set.',
        'dkim_missing' => 'Email may land in spam: DKIM is missing for :domain. Add: :records',
        'dkim_missing_unknown' => 'Email may land in spam: DKIM for :domain (selector :selector) is not seen. Add the DKIM record :provider shows for the domain.',
        'dkim_unchecked' => 'DKIM of :domain was not checked. Enter the selector of :provider under "Check DNS" and press "Check again".',
        'dns_failed' => 'The DNS records of :domain could not be checked. Press "Check again" shortly.',
        'your_provider' => 'your provider',

        'queue_alive' => 'The queue is running.',
        'queue_stale' => 'The queue is not running: email is waiting and will not go out. Check that the queue and scheduler services run on the server.',
    ],

    'sender' => [
        'help' => 'Customers see these addresses in their inbox. Use an address on your own domain, not a free one such as gmail. Orders and payments use the first pair; reminders and newsletters will use the second.',
        'transactional_address' => 'Orders: sender address',
        'transactional_name' => 'Orders: sender name',
        'marketing_address' => 'News: sender address',
        'marketing_name' => 'News: sender name',
        'reply_to' => 'Reply-to address',
        'reply_to_help' => 'Where customer replies go, for example info@yourshop.com. Optional.',
        'domain_confirmed' => 'I own this domain and have set up its DNS records',
        'domain_confirmed_help' => 'Tick this once SPF and DKIM are set up at your mail provider. Until then the page shows "sender not verified".',
    ],

    'status' => [
        'log' => 'Emails are only written to the log. Nothing is sent to customers.',
        'array' => 'Emails are collected in memory and not sent (test mode).',
        'env_mailer' => 'Emails are sent through the server setting (:mailer).',
        'smtp' => 'SMTP configured: :host, port :port.',
        'sender_unverified' => 'Sender not verified. Tick the confirmation below once the DNS records of your domain are set up.',
        'sender_verified' => 'Sender confirmed by you.',
        'password_unreadable' => 'The saved SMTP password cannot be read. Re-enter it below.',
        'not_configured' => 'Mail is not set up: nothing leaves the server.',
        'api' => 'Email is sent through :provider.',
        'key_unreadable' => 'The saved key of :provider cannot be read. Enter it again below.',
        'last_day' => 'Last 24 hours: :sent sent, :failed failed.',
    ],

    'test' => [
        'recipient' => 'Send the test to',
        'recipient_help' => 'Your own address by default. Another address is allowed once per minute.',
        'button' => 'Send test email',
        'success' => 'A test email was handed to the mail server for :to. Check that inbox.',
        'failed' => 'The test email could not be sent: :error',
        'rate_limited' => 'Please wait :seconds seconds before sending a test to another address.',
        'invalid_address' => 'Enter a single valid email address.',
        'recorded' => 'The email was only written to the log; it was not sent.',
        'sandbox' => 'The email went to the test mailbox (Mailpit), not to the recipient.',
    ],

    'test_email' => [
        'subject' => 'Test email from your shop',
        'body' => 'This is a test email. If you can read it, your shop can send email with the current settings.',
    ],

    'dns' => [
        'help' => 'An advisory look at the DNS records of your sender domain. It never blocks sending, and "not seen yet" only means it was not visible from here right now.',
        'include' => 'Provider include (optional)',
        'include_help' => 'The name your provider asks you to add to SPF, for example spf.provider.com.',
        'selector' => 'DKIM selector (optional)',
        'selector_help' => 'The first part of the DKIM name your provider gave you, for example s1 or mail.',
        'button' => 'Check DNS',
        'domain_heading' => 'Domain :domain',
        'no_domain' => 'Enter a valid sender address first, then check its domain.',
        'error' => 'The check could not run right now. Try again later.',
        'invalid' => 'This is not a valid host name, so nothing was looked up.',
        'skipped' => 'Not checked: the time for this check ran out. Try again.',
        'spf_ok' => 'SPF record found.',
        'spf_unseen' => 'SPF record not seen yet. Your provider tells you which TXT record to add on the domain.',
        'spf_include_ok' => 'The provider include is in the SPF record.',
        'spf_include_unseen' => 'The provider include is not seen yet in the SPF record. Check the exact name with your provider.',
        'dmarc_ok' => 'DMARC record found.',
        'dmarc_unseen' => 'DMARC record not seen yet. A start such as p=none is fine; see the help page.',
        'dkim_ok' => 'DKIM record found.',
        'dkim_unseen' => 'DKIM record not seen yet. DNS changes can take a few hours to appear.',
    ],

    'queue' => [
        'not_available' => 'Queue status is not available (the queue does not use the database).',
        'line' => ':queue: :count waiting, oldest :age.',
        'line_empty' => ':queue: nothing waiting.',
        'name_transactional' => 'Order emails',
        'name_marketing' => 'News emails',
        'worker_hint' => 'If emails wait for a long time, the background worker is not running or does not serve the mail queues. See the help page.',
    ],

    // ACC-1: the labels of the links in the customer-account mails
    'account' => [
        'copy_link' => 'If the link does not work, copy this address into your browser:',
        'verify' => 'Confirm your email',
        'login' => 'Log in to your account',
        'reset' => 'Set a new password',
        'email_confirm' => 'Confirm the new email',
        'privacy_confirm' => 'I confirm this request is mine',
    ],

    // ACC-4d: the request type named in the privacy.confirm mail
    // SEC-5a.1: the first sentence of account.password_reset: «forgot password», or a registration with the address of an unverified account and another password
    'password_reset_intro' => [
        'forgot' => 'we received a request for a new password for your account at :shop.',
        'registration' => 'you have started a registration at :shop with this email. Set a password to finish it.',
    ],

    'privacy_confirm' => [
        'export' => 'a copy of your personal data',
        'erase' => 'the deletion of your personal data',
    ],

    'validation' => [
        'address' => 'Enter a single valid email address, without names, commas or line breaks.',
        'name_plain' => 'Use plain text only, without line breaks or invisible control characters.',
        'name_length' => 'The name may be at most 80 characters.',
        'password_plain' => 'The password may not contain line breaks or control characters.',
        'key_plain' => 'The key may not contain line breaks or control characters.',
    ],
];
