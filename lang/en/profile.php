<?php

// STAFF-2: "My profile" (App\Filament\Pages\MyProfile).
return [

    'title' => 'My profile',
    'save' => 'Change password',
    'saved' => 'Your password was changed. Your other sessions were ended.',

    'sections' => [
        'account' => 'Profile',
        'password' => 'Change password',
        'password_help' => 'After the change you are signed out of every other browser and device; you stay signed in here.',
    ],

    'fields' => [
        'name' => 'Name',
        'email' => 'Email',
        'role' => 'Role',
        'current_password' => 'Current password',
        'new_password' => 'New password',
        'new_password_confirmation' => 'Repeat the new password',
    ],

];
