<?php

/*
 * The storefront API's own short refusals that belong to no one domain (SEC-2, SEC-3); see lang/en/api.php.
 */
return [
    'item_not_available' => 'Този продукт не е наличен.',
    'session_required' => 'Сесията ви е изтекла. Презаредете страницата и опитайте отново.',
    'promotion_code_invalid' => 'Кодът не е валиден.',
    // SEC-4a.1: POST /api/checkout/email-check from a signed-in customer or a visitor without a cart: no answer
    'email_check_refused' => 'Само гост с продукти в количката може да провери имейл.',
    // VAL-1: PUT /api/variations/{id}/stock with expected_quantity, when the stock is no longer that number (409)
    'stock' => ['changed' => 'Наличността вече е друга. Прочети текущата и опитай отново.'],
];
