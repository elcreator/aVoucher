<?php

/**
 * aVoucher configuration, merged under `cms.settings.aVoucher`.
 *
 * Override any key from `core/custom/config/cms/settings/aVoucher.php`.
 */
return [
    // Off: nothing is registered in the core except the data subject (erasure and export) listener.
    'enabled' => (bool) env('AVOUCHER_ENABLED', true),

    // Who issues the codes. A single shop today; kept per code so sellers of a future marketplace can issue their own.
    'issuer' => (string) env('AVOUCHER_ISSUER', 'shop'),

    // Optional 32 random bytes (base64 or 64 hex characters) keying the code lookup hashes and guest links.
    // Empty: a key is generated once and stored encrypted with the aFina secret. Never change it once codes exist.
    'key' => (string) env('AVOUCHER_KEY', ''),

    'codes' => [
        // Characters per code without separators (at least 12), shown in groups of `group`.
        'length' => (int) env('AVOUCHER_CODE_LENGTH', 16),
        'group' => 4,
    ],

    'gift_cards' => [
        // Issue new gift cards. Off: paid orders get none; cards already issued still work (see `redeem.enabled`).
        'enabled' => (bool) env('AVOUCHER_GIFT_CARDS', true),
        // SKUs (variant or product SKU) that sell a gift card, e.g. `GIFT-25,GIFT-50`. The unit price is the face value.
        'skus' => array_values(array_filter(array_map('trim', explode(',', (string) env('AVOUCHER_GIFT_CARD_SKUS', ''))))),
        // Issue only for lines that need no shipping (sCommerce Virtual or Service type).
        'require_virtual' => true,
        // Payment ledger kinds that issue cards. A deposit is not full payment, so it does not.
        'issue_on' => ['final', 'manual'],
        // Order payment statuses (the shop's own codes) that mean fully paid; cards wait for one. sCommerce: 3 = paid.
        'paid_statuses' => [3],
        // Days a card stays valid after issue, to the end of the last day; 0 = no expiry. Check the minimum your jurisdiction requires.
        'valid_days' => (int) env('AVOUCHER_GIFT_CARD_VALID_DAYS', 0),
        // Upper bound of cards per order line, against a mistyped quantity.
        'max_per_line' => 50,
        // Checkout contact fields (sCommerce `user_info`) with the optional recipient of all cards of the order.
        'recipient_fields' => [
            'name' => 'gift_recipient_name',
            'email' => 'gift_recipient_email',
            'message' => 'gift_message',
        ],
    ],

    // Paying with a gift card at checkout.
    'redeem' => [
        // Gift card as a payment method. Off (or the sCommerce method row `giftcard` inactive): no code entry, no holds,
        // no widget, not offered at checkout. Credit-back of orders already paid by card keeps working.
        'enabled' => (bool) env('AVOUCHER_REDEEM', true),
        // Minutes a card entered at checkout stays held for that checkout; afterwards the money is free again.
        'hold_minutes' => (int) env('AVOUCHER_HOLD_MINUTES', 30),
        // Cards one checkout may combine.
        'max_cards' => 3,
        // Failed code entries before every entry is refused, per session and per IP address (sliding window).
        'attempts' => [
            'session' => ['max' => 5, 'minutes' => 15],
            'ip' => ['max' => 20, 'minutes' => 60],
        ],
        // Credit the gift card payments of an sCommerce order back onto the cards when the order is cancelled.
        'credit_on_cancel' => true,
        // Optional page to pay the rest when the cards do not cover the order; `{order}` is the order identifier.
        'rest_url' => (string) env('AVOUCHER_REST_URL', ''),
    ],

    // Promo codes: a discount on the price before tax, never a payment.
    'promo' => [
        // Minutes a code entered at checkout keeps its reserved use; once the order exists, the use waits for payment or cancellation.
        'hold_minutes' => (int) env('AVOUCHER_PROMO_HOLD_MINUTES', 30),
        // Codes one order may combine; only promotions marked stackable combine at all.
        'max_codes' => 3,
        // Upper bound of single-use codes per avoucher:promo:generate run.
        'generate_max' => 10000,
    ],

    // aVoucher tools for AI agents, offered through eMCP (evolution-cms/emcp) when it is installed.
    'mcp' => [
        'enabled' => (bool) env('AVOUCHER_MCP', true),
        // eMCP server handle the tools join.
        'server' => 'content',
    ],

    'delivery' => [
        // Email the codes as soon as they are issued.
        'mail' => true,
        // Days a guest link from the email stays valid.
        'guest_link_days' => (int) env('AVOUCHER_GUEST_LINK_DAYS', 30),
        // Order source of the storefront pages (thank-you page and account).
        'order_source' => 'scommerce',
    ],

    // Voucher liabilities for the accountant; see docs/accounting.md. Treatments are approved by a manager, never here.
    'accounting' => [
        // Accounts and tax codes per approved treatment and movement kind (or `*`), e.g.
        // 'multi_purpose' => ['issue' => ['account' => '2851', 'tax_code' => 'MPV'], '*' => ['account' => '2851']].
        // Empty: movements carry no mapping and the accountant maps them.
        'mappings' => [],
        // What an expired card still owes: 'manual' keeps it owed until a person releases it card by card,
        // 'automatic' lets the scheduled avoucher:giftcards:expiry release it. The holder's balance stays either way.
        'expiry_release' => (string) env('AVOUCHER_EXPIRY_RELEASE', 'manual'),
    ],
];
