<?php

return [

    'title' => 'Дневник',
    'navigation_label' => 'Дневник',
    'action_created' => 'Създаден',
    'system_actor' => 'Система',

    // Читаемо име на обект там, където го знаем; другите типове се показват както са записани.
    'entities' => [
        'promotion' => 'Промокод',
        'price_list' => 'Ценови лист',
        'staff' => 'Служител',
        'role' => 'Роля',
    ],

    // STAFF-2: the field names and values of the staff and role entries
    'fields' => [
        'staff' => [
            'role' => 'Роля',
            'password' => 'Парола',
            'state' => 'Състояние',
        ],
        'role' => [
            'name' => 'Име',
            'permissions' => 'Права',
            'permissions_added' => 'Добавени права',
            'permissions_removed' => 'Премахнати права',
        ],
    ],

    'values' => [
        'changed_by_self' => 'сменена от самия служител',
        'changed_by_other' => 'зададена от друг служител',
        'active' => 'активен',
        'inactive' => 'неактивен',
    ],

    'columns' => [
        'occurred_at' => 'Дата',
        'entity_type' => 'Тип',
        'entity_id' => 'ID',
        'action' => 'Действие',
        'old_value' => 'Стара стойност',
        'new_value' => 'Нова стойност',
        'staff_name' => 'Служител',
    ],

    'filters' => [
        'date_range' => 'Период',
        'date_from' => 'От',
        'date_until' => 'До',
    ],

];
