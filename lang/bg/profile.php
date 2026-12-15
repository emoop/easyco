<?php

// STAFF-2: «Моят профил» (App\Filament\Pages\MyProfile). Admin texts: «ти».
return [

    'title' => 'Моят профил',
    'save' => 'Смени паролата',
    'saved' => 'Паролата е сменена. Другите ти сесии са прекратени.',

    'sections' => [
        'account' => 'Профил',
        'password' => 'Смяна на парола',
        'password_help' => 'След смяната ще излезеш от всички останали браузъри и устройства; тук оставаш влязъл.',
    ],

    'fields' => [
        'name' => 'Име',
        'email' => 'Имейл',
        'role' => 'Роля',
        'current_password' => 'Текуща парола',
        'new_password' => 'Нова парола',
        'new_password_confirmation' => 'Повтори новата парола',
    ],

];
