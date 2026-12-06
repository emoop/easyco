<?php

/*
 * Strings of the «Settings → Modules» page (MOD-3). bg and en move together (tests/Feature/Modules/ModulesLangParityTest.php).
 * The page is generic: it names no particular module.
 */
return [

    'page' => [
        'title' => 'Modules',
        'navigation_label' => 'Modules',
        'intro' => 'A module is an add-on that is installed separately and adds abilities to the shop. Here you switch it on or off and enter its key.',
        'empty' => 'No modules are installed.',
        'empty_help' => 'A module is an add-on that is installed separately and adds abilities to the shop.',
    ],

    'card' => [
        'version' => 'Version',
        'released' => 'Released on',
        'package' => 'Package',
        'api' => 'Compatibility with the core',
        'api_ok' => 'compatible',
        'api_bad' => 'incompatible — needs :required, the core is :core',
        'enabled' => 'Switched on',
        'yes' => 'yes',
        'no' => 'no',
        'turn_on' => 'Switch on',
        'turn_off' => 'Switch off…',
        'refused' => 'The module cannot be loaded: :reason',
        'incompatible_note' => 'While it is incompatible nothing of the module runs. The shop works as before.',
    ],

    'switch' => [
        'off_heading' => 'Switch off “:name”?',
        'off_body' => 'The module’s features stop. Its data stays. What was created with the module stays, but actions on it stop while the module is off. Switching off does not affect orders, prices or the checkout.',
        'off_confirm' => 'Switch off',
        'on_done' => 'The module is switched on. Background jobs pick it up within a minute.',
        'off_done' => 'The module is switched off. Background jobs pick up the change within a minute.',
    ],

    'licence' => [
        'heading' => 'Licence',
        'key_id' => 'Key id',
        'edition' => 'Edition',
        'domains' => 'Domains',
        'updates_until' => 'Updates until',
        'tail' => 'End of the key',
        'field' => 'Licence key',
        'field_placeholder' => 'Paste the key here',
        'field_help' => 'The key is not shown again after saving.',
        'save' => 'Save',
        'remove' => 'Remove the key',
        'remove_heading' => 'Remove the key?',
        'remove_body' => 'The module stays installed, but the features that need a licence stop. Printing and cancelling what was already created are not affected.',
        'saved' => 'The key is saved.',
        'removed' => 'The key is removed.',
        'empty_field' => 'Enter the key.',
        'too_long' => 'The key is too long (at most :max characters). Nothing was saved.',
        'state' => [
            'licensed' => 'Licensed. This version is covered for good; updates until :until.',
            'missing' => 'No key entered.',
            'unreadable' => 'The key cannot be read — enter it again.',
            'unavailable' => 'The key cannot be checked right now. Try again in a moment.',
            'invalid' => 'The key is not valid for this module.',
            'domain_mismatch' => 'The key is for :expected, but the shop is on :actual.',
            'expired_for_version' => 'This version was released on :released, after the updates ended (:until). Go back to the previous version or renew.',
        ],
        'edition_names' => [
            'standard' => 'standard',
            'internal' => 'internal',
            'dev' => 'development',
        ],
    ],

    'hints' => [
        'label' => 'Hide the hints about modules',
        'help' => 'When on, the shop does not show the short lines about available modules.',
        'saved' => 'Saved.',
    ],
];
