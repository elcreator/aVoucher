<?php

use Carbon\Carbon;
use Elcreator\aVoucher\Accounting\LiabilityLedger;
use Elcreator\aVoucher\Accounting\Movement;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Console\PromoStatsCommand;
use Elcreator\aVoucher\Promo\PromoRepository;
use Elcreator\aVoucher\Promo\PromoUsage;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Elcreator\aVoucher\Redemption\Hold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(function () {
    $this->phpZone = date_default_timezone_get();
    avoucherBoot();
});

afterEach(function () {
    Carbon::setTestNow();
    date_default_timezone_set($this->phpZone);
});

function avoucherMomentMigration(): object
{
    static $migration = null;

    return $migration ??= require avoucherPath('database/migrations/2026_12_28_000001_add_avoucher_event_moments.php');
}

/**
 * Sets the clock to an exact moment. Carbon's test clock goes through the wall time, so of the hour repeated in autumn it
 * can show only the second one in Bratislava and only the first one in New York; another one is refused here.
 */
function avoucherAt(string $moment): int
{
    $at = Carbon::parse($moment);
    Carbon::setTestNow($at);

    if (Carbon::now()->getTimestamp() !== $at->getTimestamp()) {
        throw new LogicException('The test clock cannot show ' . $moment);
    }

    return $at->getTimestamp();
}

function avoucherHeld(int $minutes = 30): Hold
{
    $id = avoucherCard()['id'];

    return app(GiftCardBalance::class)->hold(DB::table('avoucher_codes')->where('id', $id)->first(), null, $minutes);
}

/** @return array{0: object, 1: object} the promotion and a reserved use of it */
function avoucherReserved(int $minutes = 30): array
{
    $promos = app(PromoRepository::class);
    $promotion = $promos->create(['name' => 'Autumn', 'type' => 'percent', 'percent_bp' => 1000], 'test');
    $codeId = (int) $promos->addChosenCode((int) $promotion->id, 'AUTUMN10', 'test')->code_id;

    return [$promotion, app(PromoUsage::class)->reserve($promotion, $codeId, 'customer', null, $minutes)];
}

it('keeps the hash of an older movement through the migration and a move of the site', function (string $zone, string $wall, string $told) {
    avoucherZone($zone);
    $id = avoucherCard()['id'];
    $ledger = app(LiabilityLedger::class);
    $ledger->record($id, Movement::ISSUE, 5000, 'issue:old', 0);
    DB::table('avoucher_liability_movements')->update(['occurred_at' => $wall, 'occurred_ts' => null, 'day_zone' => null, 'day_zone_from' => null]);
    $before = $ledger->forCard($id)[0];

    avoucherMomentMigration()->up();
    $row = DB::table('avoucher_liability_movements')->first();
    expect($before['occurred_at'])->toBe($told)
        ->and($ledger->forCard($id)[0])->toBe($before)
        ->and([$row->occurred_at, $row->occurred_ts, $row->day_zone, $row->day_zone_from])->toBe([$wall, null, $zone, 'assumed']);

    avoucherZone($zone === 'UTC' ? 'Pacific/Auckland' : 'UTC');
    avoucherMomentMigration()->up();
    expect($ledger->forCard($id)[0])->toBe($before)
        ->and(DB::table('avoucher_liability_movements')->first())->toEqual($row);
})->with([
    'Bratislava, 1 January 00:30' => ['Europe/Bratislava', '2026-01-01 00:30:00.123', '2026-01-01T00:30:00.123+01:00'],
    'New York' => ['America/New_York', '2026-07-01 23:30:00.456', '2026-07-01T23:30:00.456-04:00'],
    'Auckland, 1 January 00:30' => ['Pacific/Auckland', '2026-01-01 00:30:00.789', '2026-01-01T00:30:00.789+13:00'],
    'the hour repeated in autumn' => ['Europe/Bratislava', '2026-10-25 02:30:00.123', '2026-10-25T02:30:00.123+01:00'],
    'UTC' => ['UTC', '2026-03-01 12:00:00.001', '2026-03-01T12:00:00.001+00:00'],
]);

it('keeps the fraction of the older column beside whole seconds', function () {
    avoucherZone('Europe/Bratislava');
    $id = avoucherCard()['id'];
    $first = Carbon::createFromTimestamp(Carbon::parse('2026-10-25T00:30:00Z')->getTimestamp(), 'Europe/Bratislava');
    $row = app(LiabilityLedger::class)->record($id, Movement::ISSUE, 5000, 'issue:new', 0, at: $first);
    $row->occurred_at = '2026-10-25 02:30:00.123';

    // The first 02:30 of that night; the wall time alone reads as the second.
    expect(app(LiabilityLedger::class)->payload($row)['occurred_at'])->toBe('2026-10-25T02:30:00.123+02:00');

    // Replaced by the server while the row was numbered: not the fraction of this moment.
    $row->occurred_at = '2026-11-02 09:15:00.456';
    expect(app(LiabilityLedger::class)->payload($row)['occurred_at'])->toBe('2026-10-25T02:30:00.000+02:00');
});

it('records a movement with its moment and zone, and hashes it alike after the site moved', function (string $zone, string $moment, string $day) {
    avoucherZone($zone);
    $id = avoucherCard()['id'];
    $ts = avoucherAt($moment);
    $ledger = app(LiabilityLedger::class);
    $row = $ledger->record($id, Movement::ISSUE, 5000, 'issue:new', 0);
    $before = $ledger->payload($row);

    expect([(int) $row->occurred_ts, $row->day_zone, $row->day_zone_from])->toBe([$ts, $zone, 'recorded'])
        ->and($row->occurred_at)->toStartWith($day)
        ->and($before['occurred_at'])->toStartWith($day)
        ->and(Carbon::parse($before['occurred_at'])->getTimestamp())->toBe($ts)
        ->and($before)->not->toHaveKeys(['occurred_ts', 'day_zone', 'day_zone_from']);

    avoucherZone('America/Los_Angeles');
    expect($ledger->payload($row))->toBe($before);
})->with([
    'Bratislava, 1 January 00:30' => ['Europe/Bratislava', '2026-12-31T23:30:00Z', '2027-01-01'],
    'New York, 1 January 00:30' => ['America/New_York', '2027-01-01T05:30:00Z', '2027-01-01'],
    'Auckland, 1 January 00:30' => ['Pacific/Auckland', '2026-12-31T11:30:00Z', '2027-01-01'],
    'the second 02:30 in autumn' => ['Europe/Bratislava', '2026-10-25T01:30:00Z', '2026-10-25'],
]);

it('frees a hold when its time is over, also as the clocks go back', function (string $zone, string $start, string $during, string $after) {
    avoucherZone($zone);
    $from = avoucherAt($start);
    $hold = avoucherHeld();
    [, $use] = avoucherReserved();
    $balance = app(GiftCardBalance::class);
    $usage = app(PromoUsage::class);

    expect((int) DB::table('avoucher_redemptions')->value('expires_ts'))->toBe($from + 1800)
        ->and((int) $use->expires_ts)->toBe($from + 1800)
        ->and(Carbon::parse(Hold::fromRow($balance->find($hold->uuid))->expiresAt)->getTimestamp())->toBe($from + 1800);

    avoucherAt($during);
    expect($balance->sweep())->toBe(0)->and($usage->sweep())->toBe(0)
        ->and($balance->activeHolds([$hold->uuid], null))->toHaveCount(1);

    avoucherAt($after);
    expect($balance->sweep())->toBe(1)->and($usage->sweep())->toBe(1)
        ->and($balance->capture($hold->uuid, 100, null, 'scommerce', '1', 'final'))->toBeNull()
        ->and((int) DB::table('avoucher_gift_cards')->value('held_minor'))->toBe(0);
})->with([
    'Bratislava, into the repeated hour' => ['Europe/Bratislava', '2026-10-24T23:40:00Z', '2026-10-24T23:59:59Z', '2026-10-25T01:05:00Z'],
    'New York, into the repeated hour' => ['America/New_York', '2026-11-01T05:40:00Z', '2026-11-01T05:55:00Z', '2026-11-01T07:00:00Z'],
    'Auckland, 1 January 00:10' => ['Pacific/Auckland', '2026-12-31T11:10:00Z', '2026-12-31T11:40:00Z', '2026-12-31T11:40:01Z'],
]);

it('keeps a hold and a reservation when the site moves east', function () {
    avoucherZone('America/New_York');
    $from = avoucherAt('2026-12-01T12:00:00Z');
    $hold = avoucherHeld();
    avoucherReserved();
    avoucherZone('Pacific/Auckland');
    avoucherAt('@' . ($from + 60));

    expect(app(GiftCardBalance::class)->sweep())->toBe(0)
        ->and(app(PromoUsage::class)->sweep())->toBe(0)
        ->and(app(GiftCardBalance::class)->capture($hold->uuid, 100, null, 'scommerce', '1', 'final'))->not->toBeNull();
});

it('does not free early what an older worker wrote without a moment', function () {
    avoucherZone('America/New_York');
    avoucherAt('2026-11-01T04:40:00Z'); // 00:40, so until 01:10, which happens twice
    $hold = avoucherHeld();
    [, $use] = avoucherReserved();

    foreach (['avoucher_redemptions', 'avoucher_promo_uses'] as $table) {
        DB::table($table)->update(['expires_ts' => null, 'day_zone' => null]);
    }

    avoucherAt('2026-11-01T05:30:00Z');
    expect(app(GiftCardBalance::class)->sweep())->toBe(0)
        ->and(app(PromoUsage::class)->sweep())->toBe(0)
        ->and(app(GiftCardBalance::class)->activeHolds([$hold->uuid], null))->toHaveCount(1);

    avoucherAt('2026-11-01T07:00:00Z');
    expect(app(GiftCardBalance::class)->sweep())->toBe(1)
        ->and(app(PromoUsage::class)->sweep())->toBe(1)
        ->and(app(PromoUsage::class)->find($use->uuid)->status)->toBe('expired');
});

it('follows a reservation an older worker extended in the older column alone', function () {
    avoucherZone('Europe/Bratislava');
    avoucherAt('2026-12-01T12:00:00Z');
    [, $use] = avoucherReserved();
    DB::table('avoucher_promo_uses')->update(['expires_at' => '2026-12-01 14:00:00']);
    $usage = app(PromoUsage::class);

    avoucherAt('2026-12-01T12:50:00Z');
    expect($usage->sweep())->toBe(0)
        ->and($usage->confirm($use->uuid, null, 'customer', 100, 'EUR', 30)->uuid)->toBe($use->uuid)
        ->and((int) $usage->find($use->uuid)->expires_ts)->toBe(Carbon::parse('2026-12-01T13:20:00Z')->getTimestamp());

    avoucherAt('2026-12-01T13:20:01Z');
    expect($usage->sweep())->toBe(1);
});

it('ends a reservation on time that was confirmed after the site moved west', function () {
    avoucherZone('Pacific/Auckland');
    $from = avoucherAt('2026-12-01T12:00:00Z');
    [, $use] = avoucherReserved();
    avoucherZone('America/New_York');
    avoucherAt('@' . ($from + 60));
    $usage = app(PromoUsage::class);
    $usage->confirm($use->uuid, null, 'customer', 100, 'EUR', 30);

    avoucherAt('@' . ($from + 60 + 1799));
    expect($usage->sweep())->toBe(0);
    avoucherAt('@' . ($from + 60 + 1801));
    expect($usage->sweep())->toBe(1);
});

it('frees older rows without a moment on time after the site moved', function (string $before, string $after) {
    avoucherZone($before);
    $from = avoucherAt('2026-12-01T12:00:00Z');
    avoucherHeld();
    avoucherReserved();

    foreach (['avoucher_redemptions', 'avoucher_promo_uses'] as $table) {
        DB::table($table)->update(['expires_ts' => null, 'day_zone_from' => 'assumed']);
    }

    avoucherZone($after);
    avoucherAt('@' . ($from + 1799));
    expect(app(GiftCardBalance::class)->sweep())->toBe(0)->and(app(PromoUsage::class)->sweep())->toBe(0);
    avoucherAt('@' . ($from + 1801));
    expect(app(GiftCardBalance::class)->sweep())->toBe(1)->and(app(PromoUsage::class)->sweep())->toBe(1);
})->with(['west' => ['Pacific/Auckland', 'America/New_York'], 'east' => ['America/New_York', 'Pacific/Auckland']]);

it('frees what is over behind a full page of rows that only looked so', function () {
    avoucherZone('Europe/Bratislava');
    $from = avoucherAt('2026-12-01T12:00:00Z');
    [, $last] = avoucherReserved();
    $row = (array) DB::table('avoucher_promo_uses')->first();
    // Extended by an older worker in the older column alone.
    $held = array_map(static fn (int $i) => ['id' => $i + 1, 'uuid' => (string) Illuminate\Support\Str::uuid(), 'expires_at' => '2026-12-02 12:00:00'] + $row, range(1, 200));
    DB::table('avoucher_promo_uses')->where('id', $row['id'])->update(['id' => 900]);
    foreach (array_chunk($held, 20) as $chunk) {
        DB::table('avoucher_promo_uses')->insert($chunk);
    }
    avoucherAt('@' . ($from + 1801));

    expect(app(PromoUsage::class)->sweep(null, 5))->toBe(1)
        ->and(app(PromoUsage::class)->find($last->uuid)->status)->toBe('expired');
});

it('keeps what an older row says about its earlier events when the site moved', function (string $created, ?string $moment, string $zone) {
    avoucherZone('Europe/Bratislava');
    avoucherAt('2026-12-01T12:00:00Z');
    $hold = avoucherHeld();
    [, $use] = avoucherReserved();

    foreach (['avoucher_redemptions', 'avoucher_promo_uses'] as $table) {
        DB::table($table)->update(['created_at' => $created, 'created_ts' => null, 'day_zone_from' => 'assumed']);
    }

    avoucherZone('America/New_York');
    app(GiftCardBalance::class)->release($hold->uuid);
    app(PromoUsage::class)->attach($use->uuid, 'scommerce', '1', 'live');

    foreach (['avoucher_redemptions' => 'released_ts', 'avoucher_promo_uses' => 'attached_ts'] as $table => $event) {
        $row = DB::table($table)->first();
        expect($row->created_ts === null ? null : (int) $row->created_ts)->toBe($moment === null ? null : Carbon::parse($moment)->getTimestamp())
            ->and($row->day_zone)->toBe($zone)
            ->and((int) $row->{$event})->toBe(Carbon::now()->getTimestamp());
    }
})->with([
    'a time that happened once' => ['2026-12-01 12:30:00', '2026-12-01T11:30:00Z', 'America/New_York'],
    'the hour repeated in autumn' => ['2026-10-25 02:30:00', null, 'Europe/Bratislava'],
]);

it('keeps the moment and zone of each event of a redemption and a promo use', function () {
    avoucherZone('Europe/Bratislava');
    $held = avoucherAt('2026-10-25T01:30:00Z');
    $hold = avoucherHeld(90);
    [, $use] = avoucherReserved(90);
    $row = DB::table('avoucher_redemptions')->first();
    expect([(int) $row->created_ts, $row->day_zone, $row->day_zone_from])->toBe([$held, 'Europe/Bratislava', 'recorded']);

    $paid = avoucherAt('2026-10-25T02:00:00Z');
    app(GiftCardBalance::class)->capture($hold->uuid, 100, null, 'scommerce', '7', 'final');
    $usage = app(PromoUsage::class);
    $usage->attach($use->uuid, 'scommerce', '7', 'live');
    $row = DB::table('avoucher_redemptions')->first();
    $attached = $usage->find($use->uuid);
    expect([(int) $row->captured_ts, $row->day_zone])->toBe([$paid, 'Europe/Bratislava'])
        ->and($row->captured_at)->toStartWith('2026-10-25 03:00:00')
        ->and([(int) $attached->attached_ts, $attached->expires_at, $attached->expires_ts])->toBe([$paid, null, null]);

    avoucherZone('America/New_York');
    $used = avoucherAt('2026-10-25T06:00:00Z');
    $usage->useOrder('scommerce', '7');
    $spent = $usage->find($use->uuid);
    $usage->cancelOrder('scommerce', '7');
    expect([(int) $spent->used_ts, (int) $spent->attached_ts, $spent->day_zone])->toBe([$used, $paid, 'America/New_York'])
        ->and((int) $usage->find($use->uuid)->released_ts)->toBe($used);
});

it('gives older rows the zone and continues a migration that stopped halfway', function () {
    avoucherZone('Europe/Bratislava');
    avoucherAt('2026-12-01T12:00:00Z');
    avoucherHeld();
    $old = (array) DB::table('avoucher_redemptions')->first(['expires_at', 'created_at']);
    Schema::table('avoucher_redemptions', static fn ($t) => $t->dropColumn(['released_ts', 'day_zone', 'day_zone_from']));
    Schema::table('avoucher_promo_uses', static fn ($t) => $t->dropColumn(['used_ts', 'day_zone_from']));

    avoucherMomentMigration()->up();
    $row = DB::table('avoucher_redemptions')->first();
    expect([$row->day_zone, $row->day_zone_from, $row->released_ts])->toBe(['Europe/Bratislava', 'assumed', null])
        ->and(['expires_at' => $row->expires_at, 'created_at' => $row->created_at])->toBe($old)
        ->and(Schema::hasColumns('avoucher_promo_uses', ['used_ts', 'day_zone_from']))->toBeTrue();

    avoucherZone('UTC');
    avoucherMomentMigration()->up();
    expect(DB::table('avoucher_redemptions')->first())->toEqual($row);
});

it('names the zone of a promotion window in the table', function () {
    avoucherZone('Pacific/Auckland');
    app(PromoRepository::class)->create(['name' => 'New Year', 'type' => 'percent', 'percent_bp' => 1000,
        'starts_at' => Carbon::parse('2027-01-01 00:30:00')], 'test');
    avoucherZone('UTC');
    $command = app(PromoStatsCommand::class);
    $command->setLaravel(Illuminate\Container\Container::getInstance());
    $tester = new CommandTester($command);
    $tester->execute([]);

    expect($tester->getDisplay())->toContain('2027-01-01T00:30:00+13:00 - … Pacific/Auckland');
});
