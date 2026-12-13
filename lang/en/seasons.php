<?php

return [

    'label' => 'Season',
    'plural_label' => 'Seasons',

    'fields' => [
        'picture' => 'Picture',
        'name' => 'Name',
        'slug' => 'Slug',
        'products_count' => 'Products',
        'created_at' => 'Created',
    ],

    'picture_help' => 'Shown on the season page. The picture stays in Media if you remove it here.',

    'products_count' => [
        'count' => '{0}No products|{1}1 product|[2,*]:count products',
    ],

    'delete_blocked' => 'Cannot delete ":name" — it is still used by :count product(s). Detach it from every product first (see the products count on the list).',
    'deleted' => 'Season deleted.',

];
