<?php

return [

    'label' => 'Роля',
    'plural_label' => 'Роли',

    'fields' => [
        'name' => 'Име',
        'permissions' => 'Права',
        'created_at' => 'Създадена',
    ],

    // STAFF-fix-1.1: the system roles, keyed by their stable code (StaffSystemRolesSeeder::CODES), not by the stored English name
    'system' => [
        'administrator' => 'Администратор',
        'manager' => 'Мениджър',
        'product_entry' => 'Въвеждане на продукти',
    ],

    'permissions_count' => '{0} Няма права|{1} :count право|[2,*] :count права',

    'table' => [
        'type' => 'Вид',
    ],

    'type' => [
        'system' => 'Системна роля',
        'custom' => 'Потребителска роля',
    ],

    'permission_groups' => [
        'Catalog' => 'Каталог',
        'Cost and pricing' => 'Себестойност и ценообразуване',
        'Orders' => 'Поръчки',
        'Point of sale' => 'Каса',
        'Shipping' => 'Доставка',
        'Content' => 'Съдържание',
        'Marketing' => 'Маркетинг',
        'Reporting' => 'Справки',
        'System' => 'Система',
    ],

    'permissions' => [
        'product_view' => 'Преглед на продукти',
        'product_manage' => 'Управление на продукти',
        'product_delete' => 'Окончателно изтриване на варианти и архивирани продукти',
        'taxonomy_manage' => 'Управление на таксономия (марки, категории, етикети)',
        'cost_view' => 'Преглед на себестойност',
        'cost_manage' => 'Управление на себестойност',
        'price_manage' => 'Управление на цени',
        'order_view' => 'Преглед на поръчки',
        'order_manage' => 'Управление на поръчки',
        'refund_cash' => 'Възстановяване в брой',
        'refund_bank' => 'Възстановяване по банков път',
        'refund_cancel' => 'Анулиране на дължимо връщане',
        'order_discount' => 'Даване на ръчна отстъпка на редове от поръчка',
        'payment_reconcile' => 'Приемане на банков превод с по-малка или по-голяма сума',
        'pos_operate' => 'Работа с касов апарат',
        'pos_discount' => 'Прилагане на отстъпки на касата',
        'shipping_manage' => 'Управление на доставката',
        'content_manage' => 'Управление на страниците',
        'promotion_manage' => 'Управление на промоции',
        'report_view' => 'Преглед на справки',
        'settings_manage' => 'Управление на настройки',
        'staff_manage' => 'Управление на персонала',
        'ai_manage' => 'Управление на AI функционалността',
        'privacy_manage' => 'Заявки за лични данни (изтегляне на данните на клиент, забравяне)',
        'customer_view' => 'Преглед на клиентите (списък и страница на клиент)',
        'modules_manage' => 'Модули (включване и изключване, лицензен ключ)',
    ],

];
