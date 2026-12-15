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

    // SEC-5c: why StaffAdministration refused a change (nothing was written)
    'refused' => [
        'no_permission' => 'You do not have the right to manage staff and roles. Nothing was saved.',
        'role_too_strong' => 'This role has permissions you do not have, so you cannot give it. Choose a role with fewer permissions. Nothing was saved.',
        'target_too_strong' => 'This staff member has permissions you do not have, so you cannot change them. Nothing was saved.',
        'own_role' => 'You cannot change your own role. Nothing was saved.',
        'own_deactivate' => 'You cannot deactivate yourself. Nothing was saved.',
        'last_administrator' => 'At least one active administrator must remain. If this is ever needed anyway, run `php artisan staff:create-administrator --force` from the server. Nothing was saved.',
        'email_taken' => 'A staff member with this email already exists. Nothing was saved.',
        'role_not_found' => 'The chosen role was not found. Nothing was saved.',
        'staff_not_found' => 'The staff member was not found. Nothing was saved.',
        'administrator_role_missing' => 'The "Administrator" system role has not been created yet. Nothing was saved.',
        'permission_too_strong' => 'A role can only contain permissions you have yourself. Nothing was saved.',
        'permission_unknown' => 'One of the chosen permissions does not exist. Nothing was saved.',
        'system_role' => 'A system role cannot be changed. Nothing was saved.',

        // STAFF-2: the own-password change
        'no_actor' => 'You are not signed in as an active staff member. Nothing was saved.',
        'wrong_current_password' => 'The current password is not correct.',
        'too_many_attempts' => 'Too many wrong attempts. Try again later.',
        'password_unchanged' => 'The new password must differ from the current one.',
        'password_policy' => 'The new password does not meet the rules.',
    ],

];
