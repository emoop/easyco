<?php

// SEC-4a: the page of the account.order_claim mail link (OrderClaimController): a guest order placed with the email of this account, attached only when the owner confirms.
return [
    'title' => 'An order was placed with your email. Is it yours?',
    'intro' => 'Order no. :number was placed without logging in, with the email of your account. If it is yours, press the button and it will appear in your account.',
    'button' => 'Yes, this order is mine',
    'note' => 'If the order is not yours, just close this page — it will not be added to your account.',
    'done_title' => 'The order was added to your account',
    'done_text' => 'Order no. :number is now in your account.',
    'view_order' => 'View the order',
    'invalid_title' => 'The link is not valid or has expired',
    'invalid_text' => 'Check that you are logged in to the account the email was sent to. If the link has expired or was already used, contact the shop.',
];
