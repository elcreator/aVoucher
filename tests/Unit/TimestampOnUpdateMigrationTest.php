<?php

use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    avoucherBoot();
});

it('creates the first required time of a table with a default', function (string $table, string $column) {
    $found = collect(Schema::getColumns($table))->firstWhere('name', $column);

    // MariaDB would otherwise add ON UPDATE CURRENT_TIMESTAMP and rewrite the time on every update.
    expect($found['nullable'])->toBeFalse()
        ->and(strtolower((string) $found['default']))->toContain('current_timestamp');
})->with([
    ['avoucher_journal', 'created_at'], ['avoucher_redemptions', 'expires_at'], ['avoucher_credits', 'created_at'],
    ['avoucher_attempts', 'created_at'], ['avoucher_treatment_rules', 'created_at'],
    ['avoucher_card_treatments', 'created_at'], ['avoucher_liability_movements', 'occurred_at'],
]);

it('changes nothing on SQLite when it takes ON UPDATE away', function () {
    $before = Schema::getColumns('avoucher_redemptions');

    (require avoucherPath('database/migrations/2026_12_27_000001_remove_avoucher_timestamp_on_update.php'))->up();

    expect(Schema::getColumns('avoucher_redemptions'))->toBe($before);
});
