<?php

use Carbon\Carbon;
use Elcreator\aVoucher\Accounting\Expiries;
use Elcreator\aVoucher\Accounting\ExpiryRefused;
use Elcreator\aVoucher\Accounting\LiabilityLedger;
use Elcreator\aVoucher\Codes\CodeExpiry;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Console\PromoCreateCommand;
use Elcreator\aVoucher\Console\PromoStatsCommand;
use Elcreator\aVoucher\Delivery\CardPresenter;
use Elcreator\aVoucher\GiftCards\GiftCardRepository;
use Elcreator\aVoucher\Promo\PromoRepository;
use Elcreator\aVoucher\Promo\PromoWindow;
use Elcreator\aVoucher\Support\SiteZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(function () {
    $this->phpZone = date_default_timezone_get();
    avoucherBoot(['accounting.expiry_release' => 'automatic']);
});

afterEach(function () {
    Carbon::setTestNow();
    date_default_timezone_set($this->phpZone);
});

/** A card sold at that moment and valid for some days, as the issuer sells it. */
function avoucherSold(string $at, int $days): object
{
    config()->set('cms.settings.aVoucher.gift_cards.valid_days', $days);
    $app = Illuminate\Container\Container::getInstance();
    $app->forgetInstance(Elcreator\aVoucher\GiftCards\GiftCardSettings::class);
    Carbon::setTestNow(Carbon::parse($at));
    avoucherShop($app, avoucherOrder([avoucherLine('GIFT-25')]));
    avoucherDeliver($app, avoucherCapture());

    return avoucherCardOf((int) DB::table('avoucher_codes')->max('id'));
}

/** The card as the shop reads it: joined, not the bare code row. */
function avoucherCardOf(int $id): object
{
    return app(GiftCardRepository::class)->byUuid((string) DB::table('avoucher_codes')->where('id', $id)->value('uuid'));
}

/** Makes the row look as written before the zone was kept. */
function avoucherOldRow(string $table, int $id, array $columns): void
{
    $new = $table === 'avoucher_codes' ? ['expires_ts'] : ['starts_ts', 'ends_ts'];
    DB::table($table)->where('id', $id)->update($columns + array_fill_keys([...$new, 'day_zone', 'day_zone_from'], null));
}

function avoucherZoneMigration(): object
{
    static $migration = null;

    return $migration ??= require avoucherPath('database/migrations/2026_12_26_000001_add_avoucher_day_zones.php');
}

/** @return array{0: int, 1: string} */
function avoucherZoneRun(Command $command, array $input): array
{
    $command->setLaravel(Illuminate\Container\Container::getInstance());
    $tester = new CommandTester($command);

    return [$tester->execute($input), $tester->getDisplay()];
}

it('keeps a gift card valid to the end of the day printed on it', function (string $zone, string $sold, string $day, string $last) {
    avoucherZone($zone);
    $card = avoucherSold($sold, 365);
    $last = Carbon::parse($last)->getTimestamp();

    expect($card->expires_at)->toBe($day . ' 23:59:59')
        ->and((int) $card->expires_ts)->toBe($last)
        ->and($card->day_zone)->toBe($zone)
        ->and(DB::table('avoucher_codes')->value('day_zone_from'))->toBe('recorded')
        ->and(app(CardPresenter::class)->forManager([$card])[0]['expires_at'])->toBe($day);

    Carbon::setTestNow(Carbon::createFromTimestamp($last)->addMilliseconds(999));
    expect(CodeRepository::usable($card))->toBeTrue()
        ->and(app(GiftCardRepository::class)->countExpiredOwing(null))->toBe(0)
        ->and(app(Expiries::class)->sweep())->toBe(0);

    Carbon::setTestNow(Carbon::createFromTimestamp($last + 1));
    expect(CodeRepository::usable($card))->toBeFalse()
        ->and(app(GiftCardRepository::class)->countExpiredOwing(null))->toBe(1)
        ->and(app(Expiries::class)->sweep())->toBe(1);

    // In the books on its last day, not in the next period.
    $movement = DB::table('avoucher_liability_movements')->where('kind', 'expiry')->first();
    expect($movement->occurred_at)->toStartWith($day . ' 23:59:59')
        ->and(Expiries::expiredOn($card))->toBe($day);
})->with([
    'Bratislava, afternoon' => ['Europe/Bratislava', '2026-12-25T15:00:00+01:00', '2027-12-25', '2027-12-25T23:59:59+01:00'],
    'Bratislava, 1 January 00:30' => ['Europe/Bratislava', '2027-01-01T00:30:00+01:00', '2028-01-01', '2028-01-01T23:59:59+01:00'],
    'New York, to 31 December' => ['America/New_York', '2025-12-31T21:00:00-05:00', '2026-12-31', '2026-12-31T23:59:59-05:00'],
    'Auckland, 1 January 00:30' => ['Pacific/Auckland', '2027-01-01T00:30:00+13:00', '2028-01-01', '2028-01-01T23:59:59+13:00'],
    'Bratislava, to the day the clocks go back' => ['Europe/Bratislava', '2025-10-25T02:30:00+02:00', '2026-10-25', '2026-10-25T23:59:59+01:00'],
]);

it('changes neither the day nor the limit of a card when the site moves', function (string $from, string $to) {
    avoucherZone($from);
    $card = avoucherSold('2026-06-01 12:00:00', 30);
    avoucherZone($to);
    $end = Carbon::parse('2026-07-01 23:59:59', $from);

    expect(CodeExpiry::day($card))->toBe('2026-07-01')
        ->and(CodeExpiry::until($card)->getTimestamp())->toBe($end->getTimestamp());

    foreach ([[0, true, 0], [1, false, 1]] as [$later, $usable, $expired]) {
        Carbon::setTestNow($end->copy()->addSeconds($later));
        expect(CodeRepository::usable($card))->toBe($usable)
            ->and(app(GiftCardRepository::class)->countExpiredOwing(null))->toBe($expired);
    }

    app(Expiries::class)->sweep();
    $ledger = app(LiabilityLedger::class);
    $movement = $ledger->forCard((int) $card->id)[1];
    $row = DB::table('avoucher_liability_movements')->where('kind', 'expiry')->first();
    expect($movement['kind'])->toBe('expiry')
        ->and($movement['occurred_at'])->toBe($end->format('Y-m-d\TH:i:s.vP'))
        ->and($row->occurred_at)->toStartWith('2026-07-01 23:59:59')
        // The sale keeps the zone it was made in.
        ->and((array) DB::table('avoucher_liability_movements')->where('kind', 'issue')->first(['occurred_ts', 'day_zone', 'day_zone_from']))
        ->toBe(['occurred_ts' => Carbon::parse('2026-06-01 12:00:00', $from)->getTimestamp(), 'day_zone' => $from, 'day_zone_from' => 'recorded'])
        ->and([(int) $row->occurred_ts, $row->day_zone])->toBe([$end->getTimestamp(), $from])
        ->and($ledger->since()['movements'][1]['payload_hash'])->toBe($movement['payload_hash'])
        ->and($ledger->history((string) $card->uuid)['movements'][1]['payload_hash'])->toBe($movement['payload_hash']);

    // Nor does a further move change it.
    avoucherZone('Europe/Bratislava');
    expect($ledger->forCard((int) $card->id)[1])->toEqual(['sequence' => 2] + $movement);
})->with([
    'west' => ['Pacific/Auckland', 'America/New_York'],
    'east' => ['America/New_York', 'Pacific/Auckland'],
    'far west, on the day before there' => ['Pacific/Kiritimati', 'Pacific/Honolulu'],
]);

it('books the expiry of a card that kept an early hour on its day, also when the site moved west', function () {
    avoucherZone('Europe/Bratislava');
    Carbon::setTestNow('2026-12-26 16:00:00');
    $id = avoucherCard()['id'];
    avoucherOldRow('avoucher_codes', $id, ['expires_at' => '2026-12-01 03:00:00.000']);
    avoucherZoneMigration()->up();
    avoucherZone('America/New_York');

    app(Expiries::class)->sweep();
    $movements = app(LiabilityLedger::class)->forCard($id);
    expect(end($movements)['kind'])->toBe('expiry')
        ->and(end($movements)['occurred_at'])->toBe('2026-12-01T03:00:00.000+01:00')
        ->and(DB::table('avoucher_liability_movements')->where('kind', 'expiry')->value('occurred_at'))->toStartWith('2026-12-01 03:00:00');
});

it('reads and hashes a movement recorded before its zone was kept as it did then', function () {
    avoucherZone('Europe/Bratislava');
    $card = avoucherSold('2026-06-01 12:00:00', 30);
    Carbon::setTestNow('2026-07-02 08:00:00');
    app(Expiries::class)->sweep();
    $ledger = app(LiabilityLedger::class);
    $kept = $ledger->forCard((int) $card->id);

    DB::table('avoucher_liability_movements')->update(['occurred_ts' => null, 'day_zone' => null]);
    $rows = DB::table('avoucher_liability_movements')->get()->all();
    avoucherZoneMigration()->up();

    expect($ledger->forCard((int) $card->id))->toBe($kept)
        ->and($kept[1]['occurred_at'])->toBe('2026-07-01T23:59:59.000+02:00')
        ->and(DB::table('avoucher_liability_movements')->get()->all())->toEqual($rows);
});

it('follows an expiry changed by hand in the older column, to the end of its day', function () {
    avoucherZone('Europe/Bratislava');
    $id = (int) avoucherSold('2026-06-01 12:00:00', 30)->id;
    Carbon::setTestNow('2026-08-10 15:00:00');
    expect(CodeRepository::usable(avoucherCardOf($id)))->toBeFalse();

    DB::table('avoucher_codes')->where('id', $id)->update(['expires_at' => '2026-08-10 00:00:00']);
    expect(CodeRepository::usable(avoucherCardOf($id)))->toBeTrue()
        ->and(app(GiftCardRepository::class)->countExpiredOwing(null))->toBe(0)
        ->and(fn () => app(Expiries::class)->quote((string) avoucherCardOf($id)->uuid))->toThrow(ExpiryRefused::class);

    Carbon::setTestNow('2026-08-11 00:00:00');
    expect(CodeRepository::usable(avoucherCardOf($id)))->toBeFalse()
        ->and(app(GiftCardRepository::class)->countExpiredOwing(null))->toBe(1);

    DB::table('avoucher_codes')->where('id', $id)->update(['expires_at' => null]);
    expect(CodeRepository::usable(avoucherCardOf($id)))->toBeTrue()
        ->and(app(GiftCardRepository::class)->countExpiredOwing(null))->toBe(0);
});

it('gives cards not expired yet the end of their day, and leaves expired ones as they were', function () {
    avoucherZone('Europe/Bratislava');
    Carbon::setTestNow('2026-12-26 16:00:00');
    $ids = [];

    foreach (['2026-12-26 15:00:00.000', '2026-12-26 17:00:00.000', '2027-12-25 15:00:00.000', '2026-10-25 02:30:00.000', null] as $i => $at) {
        $ids[$i] = avoucherCard()['id'];
        avoucherOldRow('avoucher_codes', $ids[$i], ['expires_at' => $at]);
    }

    avoucherZoneMigration()->up();
    $rows = DB::table('avoucher_codes')->orderBy('id')->get();
    $at = static fn (string $time) => Carbon::parse($time)->getTimestamp();

    expect($rows->pluck('expires_ts')->all())->toBe([$at('2026-12-26 15:00:00'), $at('2026-12-26 23:59:59'), $at('2027-12-25 23:59:59'), $at('2026-10-25T02:30:00+01:00'), null])
        ->and($rows->pluck('expires_at')->all())->toBe(['2026-12-26 15:00:00.000', '2026-12-26 17:00:00.000', '2027-12-25 15:00:00.000', '2026-10-25 02:30:00.000', null])
        ->and($rows->pluck('day_zone')->unique()->all())->toBe(['Europe/Bratislava'])
        ->and($rows->pluck('day_zone_from')->unique()->all())->toBe(['assumed'])
        ->and($rows->map(fn ($row) => CodeRepository::usable($row))->all())->toBe([false, true, true, false, true])
        ->and(array_map(fn ($row) => $row->id, app(GiftCardRepository::class)->expiredOwing(null, 10)))->toBe([$ids[0], $ids[3]]);

    // A second run changes nothing, also after the site moved.
    avoucherZone('Pacific/Auckland');
    Carbon::setTestNow('2028-01-01 00:00:00');
    avoucherZoneMigration()->up();
    expect(DB::table('avoucher_codes')->orderBy('id')->get()->all())->toEqual($rows->all());
});

it('leaves a card expired that expired in an hour the clocks repeat or skip', function (string $zone, string $expires, string $now, string $expired) {
    avoucherZone($zone);
    // Carbon's fixed clock cannot stand in the second of two equal hours of PHP's own zone.
    date_default_timezone_set('UTC');
    Carbon::setTestNow(Carbon::parse($now)->utc());
    $id = avoucherCard()['id'];
    avoucherOldRow('avoucher_codes', $id, ['expires_at' => $expires]);

    avoucherZoneMigration()->up();
    $card = avoucherCardOf($id);

    expect((int) $card->expires_ts)->toBe(Carbon::parse($expired)->getTimestamp())
        ->and(CodeRepository::usable($card))->toBeFalse()
        ->and(app(GiftCardRepository::class)->countExpiredOwing(null))->toBe(1);
})->with([
    // PHP reads the later of the two times in Bratislava, the earlier one in New York.
    'Bratislava, after both times' => ['Europe/Bratislava', '2026-10-25 02:30:00.000', '2026-10-25T12:00:00+01:00', '2026-10-25T02:30:00+01:00'],
    'New York, after both times' => ['America/New_York', '2026-11-01 01:30:00.000', '2026-11-01T12:00:00-05:00', '2026-11-01T01:30:00-04:00'],
    'New York, between the two times' => ['America/New_York', '2026-11-01 01:30:00.000', '2026-11-01T01:15:00-05:00', '2026-11-01T01:30:00-04:00'],
    'Bratislava, skipped in spring' => ['Europe/Bratislava', '2026-03-29 02:30:00.000', '2026-03-29T12:00:00+02:00', '2026-03-29T03:30:00+02:00'],
]);

it('continues a migration that stopped halfway', function () {
    avoucherZone('America/New_York');
    Carbon::setTestNow('2026-12-26 16:00:00');
    $id = avoucherCard()['id'];
    DB::table('avoucher_codes')->where('id', $id)->update(['expires_at' => '2027-12-25 15:00:00']);

    foreach (['avoucher_codes' => ['day_zone', 'day_zone_from'], 'avoucher_promotions' => ['ends_ts', 'day_zone', 'day_zone_from'],
        'avoucher_liability_movements' => ['day_zone']] as $table => $columns) {
        Schema::table($table, fn ($t) => $t->dropColumn($columns));
    }

    avoucherZoneMigration()->up();
    $row = DB::table('avoucher_codes')->where('id', $id)->first();

    expect((int) $row->expires_ts)->toBe(Carbon::parse('2027-12-25T23:59:59-05:00')->getTimestamp())
        ->and($row->day_zone)->toBe('America/New_York')
        ->and(Schema::hasColumns('avoucher_promotions', ['starts_ts', 'ends_ts', 'day_zone', 'day_zone_from']))->toBeTrue()
        ->and(Schema::hasColumns('avoucher_liability_movements', ['occurred_ts', 'day_zone']))->toBeTrue();
});

it('starts and ends a promotion at the moment its offset names', function (string $zone) {
    avoucherZone($zone);
    [$status, $out] = avoucherZoneRun(new PromoCreateCommand(), ['name' => 'Winter', '--percent' => '10', '--starts' => '2026-12-10T00:00:00Z', '--ends' => '2027-01-01T00:30:00+05:00']);
    $row = DB::table('avoucher_promotions')->first();
    $starts = Carbon::parse('2026-12-10T00:00:00Z');
    $ends = Carbon::parse('2026-12-31T19:30:00Z');

    expect($status)->toBe(0)
        ->and($out)->not->toContain('No offset')
        ->and([(int) $row->starts_ts, (int) $row->ends_ts])->toBe([$starts->getTimestamp(), $ends->getTimestamp()])
        ->and($row->starts_at)->toBe($starts->copy()->setTimezone($zone)->format('Y-m-d H:i:s'))
        ->and([$row->day_zone, $row->day_zone_from])->toBe([$zone, 'recorded']);

    // Also once the site has moved.
    foreach ([$zone, 'Asia/Tokyo'] as $now) {
        avoucherZone($now);

        foreach ([[$starts, -1, false], [$starts, 0, true], [$ends, -1, true], [$ends, 0, false]] as [$at, $later, $running]) {
            Carbon::setTestNow($at->copy()->addSeconds($later));
            expect(PromoRepository::running($row))->toBe($running);
        }
    }
})->with(['Europe/Bratislava', 'America/New_York', 'Pacific/Auckland']);

it('reads a time without an offset as the site\'s and says so', function () {
    avoucherZone('Pacific/Auckland');
    [$status, $out] = avoucherZoneRun(new PromoCreateCommand(), ['name' => 'New Year', '--percent' => '10', '--starts' => '2027-01-01 00:30', '--ends' => '2027-02-01T00:00:00Z']);

    expect($status)->toBe(0)
        ->and($out)->toContain('No offset was given for starts: read as the site\'s time, Pacific/Auckland.')
        ->and((int) DB::table('avoucher_promotions')->value('starts_ts'))->toBe(Carbon::parse('2026-12-31T11:30:00Z')->getTimestamp());
});

it('asks for the offset of a time that happens twice, and keeps the one given', function () {
    avoucherZone('Europe/Bratislava');
    [$status, $out] = avoucherZoneRun(new PromoCreateCommand(), ['name' => 'Night', '--percent' => '10', '--starts' => '2026-10-25 02:30']);
    expect($status)->toBe(1)->and($out)->toContain('happens twice in Europe/Bratislava')
        ->and(DB::table('avoucher_promotions')->count())->toBe(0);

    avoucherZoneRun(new PromoCreateCommand(), ['name' => 'Night', '--percent' => '10', '--starts' => '2026-10-25T02:30:00+01:00']);
    $row = DB::table('avoucher_promotions')->first();
    expect($row->starts_at)->toBe('2026-10-25 02:30:00')
        ->and(PromoWindow::starts($row)->toIso8601String())->toBe('2026-10-25T02:30:00+01:00')
        ->and(PromoWindow::unclear($row))->toBe([]);
});

it('asks for the offset of a time that happens twice in the zone it names', function () {
    avoucherZone('UTC');

    foreach (['2026-10-25 02:30 Europe/Bratislava' => 'Europe/Bratislava', '2026-11-01 01:30 America/New_York' => 'America/New_York'] as $text => $zone) {
        expect(fn () => PromoWindow::read($text))->toThrow(InvalidArgumentException::class, "happens twice in {$zone}");
    }

    // An abbreviation says which of the two; the site's own repeated hour does not matter to a time in another zone.
    avoucherZone('Europe/Bratislava');
    expect(PromoWindow::read('2026-10-25 02:30 CEST')->getTimestamp())->toBe(Carbon::parse('2026-10-25T00:30:00Z')->getTimestamp())
        ->and(PromoWindow::read('2026-10-25 02:30 CET')->getTimestamp())->toBe(Carbon::parse('2026-10-25T01:30:00Z')->getTimestamp())
        ->and(PromoWindow::read('2026-10-25 02:30 America/New_York')->getTimestamp())->toBe(Carbon::parse('2026-10-25T06:30:00Z')->getTimestamp());
});

it('refuses a promotion time the clocks skip', function (string $zone, string $text, string $next) {
    avoucherZone($zone);
    Carbon::setTestNow('2026-03-28 12:00:00');

    foreach (['--starts', '--ends'] as $option) {
        [$status, $out] = avoucherZoneRun(new PromoCreateCommand(), ['name' => 'Spring', '--percent' => '10', $option => $text]);
        expect($status)->toBe(1)
            ->and(preg_replace('/\s+/', ' ', $out))->toContain("does not exist in {$zone}")->toContain($next)
            ->and(DB::table('avoucher_promotions')->count())->toBe(0);
    }
})->with([
    'Bratislava' => ['Europe/Bratislava', '2026-03-29 02:30', '2026-03-29 03:30'],
    'Bratislava, first skipped second' => ['Europe/Bratislava', '2026-03-29T02:00:00', '2026-03-29 03:00'],
    'Bratislava, named in the text' => ['Europe/Bratislava', '2026-03-29 02:30 Europe/Bratislava', '2026-03-29 03:30'],
    'Bratislava, tomorrow' => ['Europe/Bratislava', 'tomorrow 02:30', '2026-03-29 03:30'],
    'New York' => ['America/New_York', '2026-03-08 2:30am', '2026-03-08 03:30'],
    'Cairo, at midnight' => ['Africa/Cairo', '2026-04-24 00:00', '2026-04-24 01:00'],
]);

it('takes every promotion time that exists', function (string $zone, string $text, string $moment) {
    avoucherZone($zone);
    Carbon::setTestNow('2026-03-28 12:00:00');
    expect(PromoWindow::read($text)->getTimestamp())->toBe(Carbon::parse($moment)->getTimestamp());
})->with([
    'before the change' => ['Europe/Bratislava', '2026-03-29 01:59:59', '2026-03-29T00:59:59Z'],
    'after the change' => ['Europe/Bratislava', '2026-03-29 03:00', '2026-03-29T01:00:00Z'],
    'with an offset' => ['Europe/Bratislava', '2026-03-29T02:30:00+01:00', '2026-03-29T01:30:00Z'],
    'UTC' => ['Europe/Bratislava', '2026-03-29T02:30:00Z', '2026-03-29T02:30:00Z'],
    'seconds since 1970' => ['Europe/Bratislava', '@1774751400', '2026-03-29T02:30:00Z'],
    'the midnight that ends the day' => ['Europe/Bratislava', '2026-03-29 24:00', '2026-03-29T22:00:00Z'],
    'an hour later, across the change' => ['Europe/Bratislava', '2026-03-29 01:30 +1 hour', '2026-03-29T01:30:00Z'],
    'a day alone whose midnight is skipped' => ['Africa/Cairo', '2026-04-24', '2026-04-23T22:00:00Z'],
]);

it('keeps the window of older promotions and lists those whose time cannot be told', function () {
    avoucherZone('Europe/Bratislava');
    $promos = app(PromoRepository::class);

    foreach (['2026-10-25 02:30:00.000' => 'Night', '2026-10-25 04:00:00.000' => 'Morning'] as $at => $name) {
        $promotion = $promos->create(['name' => $name, 'type' => 'percent', 'percent_bp' => 1000], 'test');
        avoucherOldRow('avoucher_promotions', (int) $promotion->id, ['ends_at' => $at]);
    }

    avoucherZoneMigration()->up();
    $rows = DB::table('avoucher_promotions')->orderBy('id')->get();
    [, $out] = avoucherZoneRun(new PromoStatsCommand(), []);

    expect($rows->pluck('ends_ts')->all())->toBe([null, Carbon::parse('2026-10-25T04:00:00+01:00')->getTimestamp()])
        ->and($rows->pluck('day_zone_from')->all())->toBe(['assumed', 'assumed'])
        // As before: PHP's reading, here the second of the two.
        ->and(PromoWindow::ends($rows[0])->toIso8601String())->toBe('2026-10-25T02:30:00+01:00')
        ->and($out)->toContain('Promotion 1: the time of ends happened twice in Europe/Bratislava')->not->toContain('Promotion 2:');
});

it('says which of the two moments an unclear promotion time is read as', function (string $zone, string $wall, string $read) {
    avoucherZone($zone);
    $promotion = app(PromoRepository::class)->create(['name' => 'Night', 'type' => 'percent', 'percent_bp' => 1000], 'test');
    avoucherOldRow('avoucher_promotions', (int) $promotion->id, ['starts_at' => $wall]);
    avoucherZoneMigration()->up();
    [, $out] = avoucherZoneRun(new PromoStatsCommand(), []);

    expect(PromoWindow::starts(DB::table('avoucher_promotions')->first())->toIso8601String())->toBe($read)
        ->and(preg_replace('/\s+/', ' ', $out))->toContain("happened twice in {$zone} as the clocks went back; read as starts {$read}.");
})->with([
    'the second' => ['Europe/Bratislava', '2026-10-25 02:30:00', '2026-10-25T02:30:00+01:00'],
    'the first' => ['America/New_York', '2026-11-01 01:30:00', '2026-11-01T01:30:00-04:00'],
]);

it('follows a promotion window changed by hand in the older column', function () {
    avoucherZone('America/New_York');
    $row = app(PromoRepository::class)->create(['name' => 'Moved', 'type' => 'percent', 'percent_bp' => 1000, 'ends_at' => Carbon::parse('2026-12-01')], 'test');
    DB::table('avoucher_promotions')->update(['ends_at' => '2027-01-15 00:00:00']);

    expect(PromoWindow::ends(app(PromoRepository::class)->find((int) $row->id))->toIso8601String())->toBe('2027-01-15T00:00:00-05:00');
});

it('finds the bounds of days on which the clocks change', function () {
    expect(SiteZone::dayEnd('2026-10-25', 'Europe/Bratislava') - SiteZone::dayStart('2026-10-25', 'Europe/Bratislava'))->toBe(25 * 3600 - 1)
        // Midnight is skipped in Cairo on 2026-04-24, and happens once more in Havana on 2026-11-01.
        ->and(SiteZone::wall(SiteZone::dayEnd('2026-04-23', 'Africa/Cairo'), 'Africa/Cairo'))->toBe('2026-04-23 23:59:59')
        ->and(SiteZone::wall(SiteZone::dayEnd('2026-10-31', 'America/Havana'), 'America/Havana'))->toBe('2026-10-31 23:59:59')
        ->and(SiteZone::moments('2026-03-29 02:30:00', 'Europe/Bratislava'))->toBe([])
        ->and(SiteZone::moments('2026-10-25 02:30:00', 'Europe/Bratislava'))->toHaveCount(2)
        ->and(SiteZone::moments('2026-12-26 12:00:00', 'UTC'))->toHaveCount(1);
});
