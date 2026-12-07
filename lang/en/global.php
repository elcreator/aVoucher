<?php

/**
 * English source messages. The only locale edited by hand; other locales are
 * produced from it by a translator.
 */
return [
    'module_name' => 'aVoucher',

    'codes_title' => 'Your gift cards',
    'codes_value' => 'Value',
    'codes_balance' => 'Balance',
    'codes_valid_until' => 'Valid until :date',
    'codes_void' => 'Cancelled',
    'codes_test' => 'Test card: not valid for real purchases',
    'codes_pending' => 'Your gift cards are being issued. They will appear here and in your email as soon as the payment is confirmed.',

    'guest_title' => 'Your gift cards',
    'guest_invalid' => 'This link is invalid or has expired. Ask the shop to send the gift card email again.',

    'mail_subject' => 'Your gift card from :site',
    'mail_intro' => 'Thank you for your order. Here are your gift cards:',
    'mail_intro_recipient' => 'You have received a gift card:',
    'mail_greeting' => 'Hello :name,',
    'mail_message' => 'Message from the sender:',
    'mail_link' => 'You can also view your gift cards online for :days days:',
    'mail_link_text' => 'Show my gift cards',
    'mail_keep' => 'Keep this email: the code is all you need to pay with the card.',

    'error_minimisation_policy_missing' => 'The aVoucher consumer received the payment without the order link. Remove any minimisation policy configured for it, or allow the order link, then redeliver.',
    'error_order_source_missing' => 'No order source is available. Install or enable an order source such as sCommerce, then redeliver.',
    'error_order_not_found' => 'The paid order does not exist in the order source. Check the order, then redeliver.',
    'error_order_source_failed' => 'The order could not be read. The delivery is retried.',
    'error_environment_mismatch' => 'The payment and the order belong to different environments (test and live). No card was issued.',
    'error_gift_card_unknown_product' => 'A gift card line names no catalogue product. Check the product, then redeliver.',
    'error_gift_card_not_virtual' => 'A gift card product requires shipping. Make it a Virtual product (or switch off require_virtual), then redeliver.',
    'error_gift_card_currency_mismatch' => 'A gift card line is priced in another currency than the order. No card was issued for it.',
    'error_gift_card_zero_amount' => 'A gift card line has no positive price. No card was issued for it.',
    'error_gift_card_invalid_quantity' => 'A gift card quantity is not a whole number. No card was issued for it.',
    'error_gift_card_quantity_limit' => 'A gift card line asks for more cards than max_per_line allows. Raise the limit if intended, then redeliver.',
    'error_mail_failed' => 'The gift card email could not be sent. The delivery is retried; no new code is issued.',
];
