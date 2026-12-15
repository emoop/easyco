<?php

return [

    'title' => 'Journal',
    'navigation_label' => 'Journal',
    'action_created' => 'Created',
    'system_actor' => 'System',

    // A readable entity name where the journal knows one; other types are shown as stored.
    'entities' => [
        'promotion' => 'Promo code',
        'price_list' => 'Price list',
        'staff' => 'Staff member',
        'role' => 'Role',
    ],

    // STAFF-2: the field names and values of the staff and role entries
    'fields' => [
        'staff' => [
            'role' => 'Role',
            'password' => 'Password',
            'state' => 'State',
        ],
        'role' => [
            'name' => 'Name',
            'permissions' => 'Permissions',
            'permissions_added' => 'Permissions added',
            'permissions_removed' => 'Permissions removed',
        ],
    ],

    'values' => [
        'changed_by_self' => 'changed by the staff member',
        'changed_by_other' => 'set by another staff member',
        'active' => 'active',
        'inactive' => 'inactive',
    ],

    'columns' => [
        'occurred_at' => 'Date',
        'entity_type' => 'Type',
        'entity_id' => 'ID',
        'action' => 'Action',
        'old_value' => 'Old value',
        'new_value' => 'New value',
        'staff_name' => 'Staff member',
    ],

    'filters' => [
        'date_range' => 'Date range',
        'date_from' => 'From',
        'date_until' => 'Until',
    ],

];
