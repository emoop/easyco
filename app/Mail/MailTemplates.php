<?php

namespace App\Mail;

use InvalidArgumentException;

/**
 * The code registry of mail templates (mail-design.md §5.1): each key with its closed variable list,
 * its sender identity and its category. Adding a key is a code change; merchants edit text, never structure.
 *
 * M1 registers ONE key, `order.confirmation`.
 *
 *  - SCALARS are plain-text values; they are HTML-escaped when inserted into the body and made header-safe
 *    when inserted into the subject.
 *  - BLOCKS are HTML built by code (MailBlocks) from escaped values; a block token must stand alone on its own line.
 */
final class MailTemplates
{
    public const ORDER_CONFIRMATION = 'order.confirmation';

    // ACC-1: the customer-account mails (AccountMails). Texts in resources/mail/{locale}/; a link is a code-built block, never merchant markup.
    public const ACCOUNT_VERIFY = 'account.verify';

    public const ACCOUNT_ALREADY_REGISTERED = 'account.already_registered';

    public const ACCOUNT_PASSWORD_RESET = 'account.password_reset';

    public const ACCOUNT_PASSWORD_CHANGED = 'account.password_changed';

    public const ACCOUNT_EMAIL_CONFIRM = 'account.email_confirm';

    public const ACCOUNT_EMAIL_NOTICE = 'account.email_notice';

    // ACC-4a: the confirmation after a person was forgotten (acc-4-gdpr-design.md section 4). An account-type mail: SendAccountMailJob, never mail_log.
    public const PRIVACY_ERASED = 'privacy.erased';

    // ACC-4d: the identity-confirmation request (acc-4-gdpr-design.md section 6): a signed link, valid PrivacyConfirmationRequester::VALID_DAYS days.
    public const PRIVACY_CONFIRM = 'privacy.confirm';

    /** @var array<string, array{category: string, sender: string, queue: string, scalars: list<string>, blocks: list<string>}> */
    private const DEFINITIONS = [
        self::ORDER_CONFIRMATION => [
            'category' => 'transactional',
            'sender' => 'transactional',
            'queue' => 'mail-transactional',
            'scalars' => ['shop_name', 'customer_name', 'customer_first_name', 'order_number', 'order_date', 'order_total', 'payment_method_label', 'support_email'],
            'blocks' => ['order_lines', 'order_totals', 'delivery_summary', 'payment_instructions'],
        ],
        self::ACCOUNT_VERIFY => ['category' => 'transactional', 'sender' => 'transactional', 'queue' => 'mail-transactional', 'scalars' => ['shop_name'], 'blocks' => ['action_link']],
        self::ACCOUNT_ALREADY_REGISTERED => ['category' => 'transactional', 'sender' => 'transactional', 'queue' => 'mail-transactional', 'scalars' => ['shop_name'], 'blocks' => ['login_link', 'reset_link']],
        // SEC-5a.1: `intro` = the first sentence (lang mail.password_reset_intro: «forgot password» or «finish your registration»)
        self::ACCOUNT_PASSWORD_RESET => ['category' => 'transactional', 'sender' => 'transactional', 'queue' => 'mail-transactional', 'scalars' => ['shop_name', 'intro'], 'blocks' => ['action_link']],
        self::ACCOUNT_PASSWORD_CHANGED => ['category' => 'transactional', 'sender' => 'transactional', 'queue' => 'mail-transactional', 'scalars' => ['shop_name'], 'blocks' => ['reset_link']],
        self::ACCOUNT_EMAIL_CONFIRM => ['category' => 'transactional', 'sender' => 'transactional', 'queue' => 'mail-transactional', 'scalars' => ['shop_name'], 'blocks' => ['action_link']],
        self::ACCOUNT_EMAIL_NOTICE => ['category' => 'transactional', 'sender' => 'transactional', 'queue' => 'mail-transactional', 'scalars' => ['shop_name'], 'blocks' => []],
        self::PRIVACY_ERASED => ['category' => 'transactional', 'sender' => 'transactional', 'queue' => 'mail-transactional', 'scalars' => ['shop_name'], 'blocks' => []],
        self::PRIVACY_CONFIRM => ['category' => 'transactional', 'sender' => 'transactional', 'queue' => 'mail-transactional', 'scalars' => ['shop_name', 'request_type', 'valid_days'], 'blocks' => ['action_link']],
    ];

    /**
     * MAIL-1.1: can this mail be built again from stored data, so a `mail_log` row may be sent from the log? Only the order confirmation. Every other
     * template is sent with its payload by SendAccountMailJob; its row is a trace (masked recipient, no content) and is never sent from the log.
     */
    public function canBeSentFromLog(string $key): bool
    {
        return $key === self::ORDER_CONFIRMATION;
    }

    public function has(string $key): bool
    {
        return isset(self::DEFINITIONS[$key]);
    }

    /** @throws InvalidArgumentException An unknown key is a programming error, never customer input. */
    public function get(string $key): MailTemplateDefinition
    {
        $definition = self::DEFINITIONS[$key] ?? throw new InvalidArgumentException('Unknown mail template key.');

        return new MailTemplateDefinition($key, $definition['category'], $definition['sender'], $definition['queue'], $definition['scalars'], $definition['blocks']);
    }
}
