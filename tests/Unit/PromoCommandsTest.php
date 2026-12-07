<?php

use Elcreator\aVoucher\Console\PromoCreateCommand;
use Elcreator\aVoucher\Console\PromoDisableCommand;
use Elcreator\aVoucher\Console\PromoGenerateCommand;
use Elcreator\aVoucher\Console\PromoStatsCommand;
use Elcreator\aVoucher\Promo\PromoRedeemer;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(function () {
    $this->app = avoucherBoot();
});

function avoucherRun(string $class, array $input): array
{
    $command = new $class();
    $command->setLaravel(Illuminate\Container\Container::getInstance());
    $tester = new CommandTester($command);
    $status = $tester->execute($input);

    return [$status, $tester->getDisplay()];
}

it('creates a promotion with a public code from the console', function () {
    [$status, $out] = avoucherRun(PromoCreateCommand::class, ['name' => 'Summer sale', '--code' => 'summer10', '--percent' => '12.5', '--currency' => 'eur',
        '--min-subtotal' => '30.00', '--skus' => 'shirt, shoes', '--categories' => '3,7', '--max-uses' => '100', '--max-uses-per-customer' => '1',
        '--starts' => '2026-12-01 00:00', '--ends' => '2027-01-01 00:00', '--shipping' => true]);
    $row = DB::table('avoucher_promotions')->first();

    expect($status)->toBe(0)
        ->and($out)->toContain('promotion 1 "Summer sale" (12.5 %) with the code SUMMER10')
        ->and($row)->toMatchArray(['discount_type' => 'percent', 'percent_bp' => 1250, 'currency' => 'EUR', 'min_subtotal_minor' => 3000,
            'skus' => '["SHIRT","SHOES"]', 'category_ids' => '[3,7]', 'max_uses' => 100, 'max_uses_per_customer' => 1, 'stackable' => 0, 'include_shipping' => 1, 'created_by' => 'console'])
        ->and(DB::table('avoucher_promo_codes')->value('display'))->toBe('SUMMER10');
});

it('refuses an incomplete or contradictory promotion', function (array $input, string $message) {
    [$status, $out] = avoucherRun(PromoCreateCommand::class, ['name' => 'Bad'] + $input);

    expect($status)->toBe(1)
        ->and($out)->toContain($message)
        ->and(DB::table('avoucher_promotions')->count())->toBe(0);
})->with([
    'both' => [['--percent' => '10', '--amount' => '5'], 'either --percent or --amount'],
    'neither' => [[], 'either --percent or --amount'],
    'no currency' => [['--amount' => '5.00'], 'need --currency'],
    'bad amount' => [['--amount' => '5.001', '--currency' => 'EUR'], 'is not an amount in EUR'],
    'bad percent' => [['--percent' => 'ten'], 'up to 2 decimals'],
    'window' => [['--percent' => '10', '--starts' => '2027-01-01', '--ends' => '2026-12-01'], 'ends after it starts'],
]);

it('generates single-use codes into a new file and never prints them', function () {
    avoucherRun(PromoCreateCommand::class, ['name' => 'Flyer', '--amount' => '5.00', '--currency' => 'EUR', '--max-uses-per-customer' => '1']);
    $path = AVOUCHER_TEST_ROOT . '/codes-' . uniqid() . '.txt';

    [$status, $out] = avoucherRun(PromoGenerateCommand::class, ['promotion' => '1', 'count' => '5', '--output' => $path]);
    $codes = array_values(array_filter(explode("\n", (string) file_get_contents($path))));
    [$again, $refused] = avoucherRun(PromoGenerateCommand::class, ['promotion' => '1', 'count' => '5', '--output' => $path]);

    expect($status)->toBe(0)
        ->and($out)->toContain('wrote 5 single-use code(s) of promotion 1')
        ->and($codes)->toHaveCount(5)
        ->and($out)->not->toContain($codes[0])
        ->and($again)->toBe(1)
        ->and($refused)->toContain('exists already')
        // The second run made no codes and left the first file as it was.
        ->and(DB::table('avoucher_promo_codes')->count())->toBe(5)
        ->and(count(array_filter(explode("\n", (string) file_get_contents($path)))))->toBe(5)
        ->and(app(PromoRedeemer::class)->apply($codes[3])->ok())->toBeTrue();
});

it('refuses to generate without a file, for an unknown promotion, or beyond the limit', function () {
    avoucherRun(PromoCreateCommand::class, ['name' => 'Flyer', '--percent' => '10']);
    $path = AVOUCHER_TEST_ROOT . '/codes-' . uniqid() . '.txt';

    [$noFile, $noFileOut] = avoucherRun(PromoGenerateCommand::class, ['promotion' => '1', 'count' => '5']);
    [$unknown] = avoucherRun(PromoGenerateCommand::class, ['promotion' => '9', 'count' => '5', '--output' => $path]);
    [$tooMany, $tooManyOut] = avoucherRun(PromoGenerateCommand::class, ['promotion' => '1', 'count' => '10001', '--output' => $path]);

    expect($noFile)->toBe(1)
        ->and($noFileOut)->toContain('never printed')
        ->and($unknown)->toBe(1)
        ->and($tooMany)->toBe(1)
        ->and($tooManyOut)->toContain('1 to 10000')
        ->and(file_exists($path))->toBeFalse()
        ->and(DB::table('avoucher_promo_codes')->count())->toBe(0);
});

it('lists usage statistics and disables a promotion', function () {
    avoucherRun(PromoCreateCommand::class, ['name' => 'Summer', '--code' => 'SUMMER10', '--percent' => '10', '--max-uses' => '50']);
    app(PromoRedeemer::class)->apply('SUMMER10');

    [, $stats] = avoucherRun(PromoStatsCommand::class, []);
    [$status, $out] = avoucherRun(PromoDisableCommand::class, ['promotion' => '1', '--reason' => 'ended early', '--actor' => 'manager-3']);
    [, $again] = avoucherRun(PromoDisableCommand::class, ['promotion' => '1']);
    AvoucherVisitor::as('sess-b');

    expect($stats)->toContain('Summer')->toContain('running')->toContain('10 %')->toContain('SUMMER10')->toContain('50')
        ->and($status)->toBe(0)
        ->and($out)->toContain('promotion 1 disabled')
        ->and($again)->toContain('was disabled already')
        ->and(DB::table('avoucher_promotions')->value('status'))->toBe('disabled')
        ->and(DB::table('avoucher_journal')->where('action', 'promo_disabled')->value('actor'))->toBe('manager-3')
        ->and(app(PromoRedeemer::class)->apply('SUMMER10')->error)->toBe(PromoRedeemer::INVALID);
});
