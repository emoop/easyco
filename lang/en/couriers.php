<?php

/*
 * Courier strings (courier-integration-design.md §5, stage COUR-1a): the «Couriers» settings page. bg/en are kept together
 * (tests/Feature/Couriers/CouriersLangParityTest.php). Error codes are a CLOSED list: the page shows one of these texts for a
 * code, never what a courier answered.
 */
return [

    'page' => [
        'title' => 'Couriers',
        'navigation_label' => 'Couriers',
        'intro' => 'Each courier is an extension that stays switched off until you switch it on. A courier that is off costs nothing: no nightly download, no script in the checkout, no request to the courier. Offices and lockers are kept in our own database and refreshed every night.',
        'save_label' => 'Save',
        'saved_notification' => 'Courier settings saved.',
        'no_couriers' => 'No courier is installed.',
    ],

    // COUR-UI-1: one courier at a time (tabs) and its card.
    'tabs' => [
        'confirm_leave' => 'You have unsaved changes. Discard them and open the other courier?',
        'aria_label' => 'Couriers',
    ],

    'state' => [
        'off' => 'Off',
        'ready' => 'On',
        'missing' => 'Data missing',
    ],

    'env' => [
        'active' => 'Active',
        'filled' => 'Filled in',
        'missing' => 'Data missing',
    ],

    'sections' => [
        'general' => 'General',
    ],

    // COUR-3a.5: «Sender and warehouse» (no secrets)
    'sender' => [
        'section' => 'Sender and warehouse',
    ],

    // The names couriers are shown under in a choice (the shipping-method form).
    'names' => [
        'econt' => 'Econt',
        'speedy' => 'Speedy',
        'boxnow' => 'BOX NOW',
    ],

    // VAL-2e: един модул на точка. Първият запазва мястото; вторият е отказан и се показва в картата му в «Модули» (App\Modules\ModuleConflictLines).
    'module_conflict' => [
        'line' => 'Conflict (:point, :courier): the seat is already taken by the module “:holder”. This module is not registered for it and will not be used there.',
        'points' => [
            'assembler' => 'waybill assembly',
            'panel' => 'waybill panel',
            'address_orders' => 'waybills to an address',
        ],
    ],

    // MOD-4 (X6): the one neutral line where a feature is only in a module. Plain text; shown by App\Modules\ModuleHintLines, never on the storefront.
    'module_hint' => [
        'waybill' => 'One-click waybill — the Courier Pro module',
        'link' => 'Modules',
    ],

    // COUR-3a.1: the merchant's choices per courier (not per environment): «Waybills» and the cash-on-delivery receipt (courier-integration-design.md §15.6).
    'options' => [
        'section' => 'Waybills and cash on delivery',
        'waybills' => 'Waybills',
        'waybills_help' => 'Manual: the waybill is made in the courier profile and its number can be typed into the order. One click: from the order.',
        'waybills_no_gateway' => 'Automatic creation will come later. For now waybills are made in the courier profile and the number is typed into the order.',
        'cod_accounting' => 'Receipt for cash on delivery',
        'cod_accounting_help' => 'Who issues the receipt of a cash-on-delivery parcel, as in your agreement with the courier. Only stored and shown.',
        'order_number_prefix' => 'Order number prefix',
        'order_number_prefix_help' => 'Optional, up to 8 letters and digits. On a test site use e.g. TEST so test numbers never collide with real ones.',
        'values' => [
            'manual' => 'Manual (in the courier profile)',
            'one_click' => 'One click from the order',
            'merchant_receipt' => 'Receipt from the shop, in the parcel',
            'courier_receipt' => 'Receipt from the courier',
            'cod_agreement' => 'By the cash-on-delivery agreement',
        ],
    ],

    'common' => [
        'disabled_suffix' => 'disabled',
        'enabled' => 'Enabled',
        'enabled_help' => 'Off by default. While it is off, the courier is never scheduled and never called.',
        'environment' => 'Environment',
        'environment_help' => 'Which set of credentials below is used. Test and production credentials are stored separately.',
        'env_test' => 'Test',
        'env_production' => 'Production',
        'map_enabled' => 'Map in the checkout',
        'map_enabled_help' => 'Next to the office list the customer gets a button that opens the courier’s own map. The map is loaded only when it is pressed.',
        'section_test' => 'Test environment',
        'section_production' => 'Production environment',
    ],

    'secret' => [
        'saved_placeholder' => 'Saved — leave empty to keep it',
        'help_none' => 'Not set. It is stored encrypted and is never shown again.',
        'help_saved' => 'A value is saved. Type a new one only to replace it.',
        'help_unreadable' => 'The saved value cannot be read (the application key changed). Enter it again.',
    ],

    'test' => [
        'button' => 'Check the connection',
        'help' => 'Uses the SAVED settings of the selected environment; save first. It makes one harmless call and shows only OK or a short error code.',
        'ok' => 'The connection works.',
        'failed' => 'The connection failed: :message (:code)',
    ],

    'errors' => [
        'not_enabled' => 'the courier is not enabled',
        'too_many_checks' => 'too many checks in a minute, wait a little',
        'not_configured' => 'the credentials are not filled in',
        'api_host_missing' => 'the API address is not set',
        'credentials_unreadable' => 'a saved secret cannot be read',
        'auth_failed' => 'the credentials were refused',
        'account_disabled' => 'the account is disabled',
        'not_found' => 'the address was not found',
        'rate_limited' => 'the courier asked us to slow down',
        'courier_unavailable' => 'the courier is not available',
        'courier_error' => 'the courier answered with an error of its own',
        'courier_error_code' => 'Error from :courier (code :code)',
        'http_error' => 'the courier answered with an error',
        'invalid_response' => 'the answer was not what was expected',
        'host_not_allowed' => 'the address is not allowed',
        'scheme_not_allowed' => 'the address is not allowed',
        'redirect_refused' => 'the courier redirected the request',
        'response_too_large' => 'the answer was too large',
        'timeout' => 'the courier did not answer in time',
        'connection_failed' => 'no connection to the courier',
        'invalid_request' => 'the request was refused',
        'unknown_error' => 'unknown error',
        'shrink' => 'the new list was much shorter, so nothing was changed',
        'unexpected_error' => 'unexpected error',
    ],

    'sync' => [
        'heading' => 'Points list',
        'button' => 'Update now',
        'queued' => 'The update of :courier is queued.',
        'throttled' => 'The list was updated a moment ago. Try again in a few minutes.',
        'not_enabled' => 'Enable the courier first.',
        'forbidden' => 'You may not start an update.',
        'never' => 'The list has not been updated yet. It is refreshed every night at 03:40.',
        'last' => 'Last update: :when — :outcome. Points seen :seen, new :new, changed :changed, deactivated :deactivated, skipped :skipped.',
        'last_error' => 'Reason: :message (:code)',
        'outcome' => [
            'ok' => 'done',
            'partial' => 'done, some items were skipped',
            'failed' => 'failed',
            'refused_shrink' => 'refused: the list was much shorter than before',
        ],
    ],

    'report' => [
        'heading' => 'Settlements and points',
        'line' => 'Settlements matched: :mapped. Not matched (own rows): :unmatched. Split in two or more: :splits. Active points: :total, without a settlement: :unmapped.',
        'unmatched_names' => 'Not matched: :names',
        'split_names' => 'Split: :names',
        'built_at' => 'Settlements last built: :when.',
        'never_built' => 'The settlements have not been built yet. They are built with the first update and rebuilt every Sunday at 04:00.',
        'no_settlements' => 'Points without a settlement of their own stay selectable under the name the courier gives them.',
    ],

    'econt' => [
        'username' => 'User name (Econt)',
        'password' => 'Password (Econt)',
    ],

    'speedy' => [
        'username' => 'User name (Speedy)',
        'password' => 'Password (Speedy)',
    ],

    'boxnow' => [
        'api_host' => 'API address',
        'api_host_help' => 'The host name BOX NOW gave you with your credentials, for example api-….boxnow.bg. Only a host on boxnow.bg or boxnow.gr is accepted.',
        'partner_id' => 'Partner ID (map)',
        'client_id' => 'Client ID',
        'client_secret' => 'Client secret',
        'origin_id' => 'Warehouse number',
        'origin_id_help' => 'The number of the place you send from in your BOX NOW partner account (the number BOX NOW gave for your warehouse). For example 2. If you are not sure, ask BOX NOW support or check the partner portal. The test and the production site have separate numbers. One warehouse is supported.',
        'sender_name' => 'Sender name',
        'sender_name_help' => 'The company or person BOX NOW shows as the sender.',
        'sender_phone' => 'Sender phone',
        'sender_phone_help' => 'A phone number to reach you. It is stored in international form (+359…).',
        'sender_email' => 'Sender e-mail',
        'sender_email_help' => 'The e-mail BOX NOW contacts you on.',
    ],

    'validation' => [
        'origin_id' => 'The warehouse number is 1 to 20 characters: letters, digits, a dash or an underscore.',
        'sender_phone' => 'Enter a valid phone number, for example 0888 123 456 or +359 888 123 456.',
        'sender_email' => 'Enter a valid e-mail address.',
        'api_host' => 'Enter a plain host name on boxnow.bg or boxnow.gr, without https:// or a path.',
        'secret_plain' => 'The value contains characters that are not allowed.',
    ],
];
