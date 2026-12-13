<?php

return [

    'label' => 'Стойност на атрибут',
    'plural_label' => 'Стойности на атрибути',
    // Sidebar-only — the resource's own label above stays unchanged
    // for page titles/breadcrumbs/delete confirmations.
    'navigation_label' => 'Атрибути стойности',

    'picture_help' => 'Снимката остава в Медия, ако я махнете оттук.',

    'colour_none' => 'Без цвят',
    'colour_missing' => 'няма цвят — ще се покаже като текст',
    'errors' => ['colour' => 'Цветът трябва да е във вида #rrggbb.'],

    'fields' => [
        'colour' => 'Цвят',
        'picture' => 'Снимка',
        'attribute_definition_id' => 'Атрибут',
        'value' => 'Стойност',
        'sort_order' => 'Ред на сортиране',
        'descriptive_count' => 'Използва се описателно',
        'axis_count' => 'Използва се като опция за вариант',
        'created_at' => 'Създадена',
    ],

    'products_count' => [
        'descriptive' => '{0}0|{1}1 продукт|[2,*]:count продукта',
        'axis' => '{0}0|{1}1 продукт|[2,*]:count продукта',
    ],

    'delete_blocked' => [
        'descriptive_only' => 'Не може да се изтрие „:name“ — използва се описателно от :descriptive продукт(а). Премахнете цялото използване, преди да изтриете.',
        'axis_only' => 'Не може да се изтрие „:name“ — използва се като опция за вариант от :axis продукт(а). Премахнете цялото използване, преди да изтриете.',
        'both' => 'Не може да се изтрие „:name“ — използва се описателно от :descriptive продукт(а) и като опция за вариант от :axis продукт(а). Премахнете цялото използване, преди да изтриете.',
    ],
    'deleted' => 'Стойността на атрибут е изтрита.',

];
