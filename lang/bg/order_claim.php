<?php

// SEC-4a: the page of the account.order_claim mail link (OrderClaimController): a guest order placed with the email of this account, attached only when the owner confirms.
return [
    'title' => 'Направена е поръчка с вашия имейл. Ваша ли е?',
    'intro' => 'Поръчка № :number е направена без вход в профила, с имейла на вашия профил. Ако е ваша, натиснете бутона и ще я виждате в профила си.',
    'button' => 'Да, поръчката е моя',
    'note' => 'Ако поръчката не е ваша, просто затворете страницата — тя няма да бъде добавена към профила ви.',
    'done_title' => 'Поръчката е добавена към профила ви',
    'done_text' => 'Поръчка № :number вече е в профила ви.',
    'view_order' => 'Вижте поръчката',
    'invalid_title' => 'Връзката не е валидна или е изтекла',
    'invalid_text' => 'Проверете дали сте влезли в профила, за който е писмото. Ако връзката е изтекла или вече е използвана, свържете се с магазина.',
];
