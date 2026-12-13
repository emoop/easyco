<?php

return [

    'label' => 'Staff Member',
    'plural_label' => 'Staff',

    'fields' => [
        'name' => 'Name',
        'email' => 'Email',
        'password' => 'Password',
        'password_help_edit' => 'Leave blank to keep the current password',
        'role' => 'Role',
        'is_active' => 'Active',
        'created_at' => 'Created',
    ],

    'password' => [
        'required' => 'Enter a password.',
        'too_short' => 'The password must be at least 12 characters. Every letter counts as one, Cyrillic too.',
        'too_long' => 'The password may be at most 72 bytes (a Cyrillic letter takes 2 bytes).',
        'same_as_email' => 'The password cannot be the same as the email.',
        'common' => 'This password is too common. Choose another one.',
    ],

    'notifications' => [
        'cannot_deactivate_last_active' => 'Cannot deactivate the last active staff member — you would be locked out of the panel. If this is ever needed anyway, run `php artisan staff:create-administrator --force` from the server.',
    ],

];
