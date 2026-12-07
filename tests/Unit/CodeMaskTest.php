<?php

use Elcreator\aVoucher\Codes\CodeGenerator;
use Elcreator\aVoucher\Codes\CodeMask;

// Fixed ids without 0 or 1, so they are as close to the code alphabet as an id gets.
const AVOUCHER_MASK_UUID = '7c3e4a5b-7d3a-4b2e-9b4e-a83c672c8722';
const AVOUCHER_MASK_BUG_UUID = '5f3c2b7e-4d6a-4c8e-a830-671c872215e9';

it('masks codes in every form a code is written or typed', function (string $text, string $masked) {
    expect(CodeMask::redact($text))->toBe($masked);
})->with([
    'generated' => ['7KQM-X2HD-9RTB-WP4C', '[code]'],
    'undashed' => ['7KQMX2HD9RTBWP4C', '[code]'],
    'typed lowercase' => ['7kqm-x2hd-9rtb-wp4c', '[code]'],
    'typed lowercase undashed' => ['7kqmx2hd9rtbwp4c', '[code]'],
    'typed mixed case' => ['7Kqm-X2hd-9RtB-Wp4c', '[code]'],
    'typed mixed case undashed' => ['7kQmX2hD9rTbWp4C', '[code]'],
    'typed mixed case spaced' => ['customer typed 7Kqm x2HD 9rtb WP4c please', 'customer typed [code] please'],
    'spaced, a word of group length goes along' => ['card 7Kqm x2HD 9rtb WP4c', '[code]'],
    'underscores' => ['7KQM_X2HD_9RTB_WP4C', '[code]'],
    'spaced' => ['7KQM X2HD 9RTB WP4C', '[code]'],
    'spaced lowercase in a sentence' => ['customer typed 7kqm x2hd 9rtb wp4c at checkout', 'customer typed [code] at checkout'],
    'test prefix' => ['TEST-7KQM-X2HD-9RTB-WP4C', '[code]'],
    'ungrouped with prefix' => ['TEST-7KQMX2HD9RTB', '[code]'],
    'groups of 3' => ['7KQ-MX2-HD9-RTB', '[code]'],
    'groups of 5, short last' => ['7KQMX-2HD9R-TBWP4-C', '[code]'],
    'in punctuation' => ['refund of (7KQM-X2HD-9RTB-WP4C).', 'refund of ([code]).'],
    'quoted' => ['"7KQM-X2HD-9RTB-WP4C"', '"[code]"'],
    'after a double hyphen' => ['card--7KQM-X2HD-9RTB-WP4C', 'card--[code]'],
    'glued to a word, masked whole' => ['order-7KQM-X2HD-9RTB-WP4C', '[code]'],
    'two codes' => ['7KQM-X2HD-9RTB-WP4C and 2345-6789-ABCD-EFGH', '[code] and [code]'],
    'next to ids' => ['card 7KQM-X2HD-9RTB-WP4C of order ' . AVOUCHER_MASK_BUG_UUID, 'card [code] of order ' . AVOUCHER_MASK_BUG_UUID],
]);

it('leaves ids, order numbers and near misses untouched', function (string $text) {
    expect(CodeMask::redact($text))->toBe($text);
})->with([
    'uuid' => [AVOUCHER_MASK_UUID],
    'uppercase uuid' => [strtoupper(AVOUCHER_MASK_UUID)],
    'uuid from the journal' => [AVOUCHER_MASK_BUG_UUID],
    'uuid in a sentence' => ['redemption ' . AVOUCHER_MASK_UUID . ' released'],
    'hex id' => ['a83c672c8722f5e9'],
    'order number of digits 2-9' => ['9876543298765432'],
    'order ref' => ['ORD-2024-000123'],
    '11 symbols' => ['7KQM-X2HD-9RT'],
    'a zero' => ['7KQM-X2HD-9RT0'],
    'a letter O' => ['O7KQ-MX2H-D9RT'],
    'CamelCase names' => ['PaymentCaptured OrderUpdatedEvent GiftCardRedeemedEvent'],
    'mixed case hex' => ['A83c672C8722f5E9'],
    'mixed case 11 symbols' => ['7Kqm-X2hd-9Rt'],
    'mixed case with a letter I' => ['7Kqm-X2hd-9RtI'],
    'mixed case words spaced' => ['Card Sent Back Last Week'],
    'unequal groups' => ['PAYMENT_CAPTURED'],
    'piece of a longer id' => ['a830-671c872215e9'],
    'plain words in a sentence' => ['card was sent back last week'],
    'long plain words' => ['payment was unsuccessful, card subsequently voided; refunded unexpectedly, replacements sent'],
    'short groups spaced' => ['ABCD EFGH'],
    'empty' => [''],
]);

it('masks every code the generator can make, whole', function () {
    foreach ([[16, 4], [12, 0], [12, 3], [32, 8], [20, 6], [13, 4]] as [$length, $group]) {
        $generator = new CodeGenerator($length, $group);

        for ($i = 0; $i < 50; $i++) {
            foreach ([$generator->generate(), $generator->generate('TEST')] as $code) {
                expect(CodeMask::redact("gift {$code}, thanks"))->toBe('gift [code], thanks', $code);

                // Typed lower or mixed case needs a letter beyond a-f (else it reads as a hex id) and, ungrouped, a digit.
                $body = strtolower(str_replace('-', '', preg_replace('/^TEST-/', '', $code)));

                if (preg_match('/[g-z]/', $body) === 1 && ($group > 0 || preg_match('/[2-9]/', $body) === 1)) {
                    $mixed = implode('', array_map(static fn (string $c, int $k) => $k % 2 ? strtolower($c) : $c, str_split($code), array_keys(str_split($code))));

                    expect(CodeMask::redact(strtolower($code)))->toBe('[code]', $code)
                        ->and(CodeMask::redact("gift {$mixed}."))->toBe('gift [code].', $mixed);
                }
            }
        }
    }
});
