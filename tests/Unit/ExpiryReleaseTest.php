<?php

use Elcreator\aFina\Admin\AdminFailure;
use Carbon\Carbon;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aVoucher\Accounting\Expiries;
use Elcreator\aVoucher\Accounting\ExpiryRefused;
use Elcreator\aVoucher\Accounting\LiabilityLedger;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Console\ExpiryCommand;
use Elcreator\aVoucher\Manager\VoucherTab;
use Elcreator\aVoucher\Mcp\Tools;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Tester\CommandTester;

require_once __DIR__ . '/../Support/McpStubs.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 10:00:00');
    $this->app = avoucherBoot();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** @return array{id: int, uuid: string} a card that expired on 2026-12-01 */
function avoucherExpired(int $minor = 5000, string $environment = 'live'): array
{
    $id = avoucherCard($minor, $environment, 'EUR', Carbon::parse('2026-12-01 09:00:00'))['id'];

    return ['id' => $id, 'uuid' => (string) DB::table('avoucher_codes')->where('id', $id)->value('uuid')];
}

function avoucherExpiresAt(int $id, string $at): void
{
    DB::table('avoucher_codes')->where('id', $id)->update(['expires_at' => $at]);
}

function avoucherSpend(int $id, int $minor): string
{
    $balance = app(GiftCardBalance::class);
    $hold = $balance->hold(DB::table('avoucher_codes')->where('id', $id)->first(), null, 30);

    return $balance->capture($hold->uuid, $minor, null, 'scommerce', '2001', 'final')->uuid;
}

function avoucherKinds(int $id): array
{
    return array_column(app(LiabilityLedger::class)->forCard($id), 'kind');
}

function avoucherExpiryTester(): CommandTester
{
    $command = new ExpiryCommand();
    $command->setLaravel(Illuminate\Container\Container::getInstance());

    return new CommandTester($command);
}

function avoucherRefusal(Closure $call): ExpiryRefused
{
    $e = avoucherCaught($call);
    expect($e)->toBeInstanceOf(ExpiryRefused::class);

    return $e;
}

function avoucherReleaseRefusal(Closure $call): AdminFailure
{
    try {
        $call();
    } catch (AdminFailure $e) {
        return $e;
    }

    throw new RuntimeException('The release did not fail.');
}

it('releases nothing by itself unless the setting says automatic', function (array $config, bool $automatic) {
    $this->app = avoucherBoot($config);
    $card = avoucherExpired();

    expect(app(Expiries::class)->automatic())->toBe($automatic)
        ->and(app(Expiries::class)->sweep())->toBe($automatic ? 1 : 0)
        ->and(avoucherKinds($card['id']))->toBe($automatic ? ['opening', 'expiry'] : [])
        ->and((int) avoucherCardRow($card['id'])->balance_minor)->toBe(5000);
})->with([
    'default' => [[], false],
    'manual' => [['accounting.expiry_release' => 'manual'], false],
    'mistyped' => [['accounting.expiry_release' => 'auto'], false],
    'section overridden without the key' => [['accounting' => ['mappings' => []]], false],
    'automatic' => [['accounting.expiry_release' => 'automatic'], true],
]);

it('lists expired cards that still owe money with the amount and expiry day from the command, and releases none', function () {
    $card = avoucherExpired();
    avoucherExpired(1234, 'test');
    avoucherCard(9900, 'live', 'EUR', Carbon::parse('2027-06-01'));
    avoucherCard(8800);

    $tester = avoucherExpiryTester();

    expect($tester->execute([]))->toBe(0)
        ->and($tester->getDisplay())->toContain($card['uuid'])->toContain('50.00 EUR  expired 2026-12-01  live')->toContain('12.34 EUR  expired 2026-12-01  test')
        ->toContain('2 expired card(s) still owe money')->not->toContain('99.00')->not->toContain('88.00')
        ->and(DB::table('avoucher_liability_movements')->count())->toBe(0);
});

it('releases one card from the command after a confirmation that shows the amount', function () {
    $card = avoucherExpired();
    $other = avoucherExpired(700);
    $tester = avoucherExpiryTester();

    expect($tester->execute(['--release' => $card['uuid']]))->toBe(1)
        ->and($tester->getDisplay())->toContain('--actor')
        ->and($tester->execute(['--release' => $card['uuid'], '--actor' => 'ann'], ['interactive' => false]))->toBe(1)
        ->and(avoucherKinds($card['id']))->toBe([]);

    $tester->setInputs(['no']);
    expect($tester->execute(['--release' => $card['uuid'], '--actor' => 'ann']))->toBe(1)
        ->and($tester->getDisplay())->toContain('Release 50.00 EUR of the card ****-')->toContain('expired on 2026-12-01')->toContain('Nothing was released')
        ->and(avoucherKinds($card['id']))->toBe([]);

    $tester->setInputs(['yes']);
    expect($tester->execute(['--release' => $card['uuid'], '--actor' => 'ann']))->toBe(0)
        ->and($tester->getDisplay())->toContain('Released 50.00 EUR')
        ->and(avoucherKinds($card['id']))->toBe(['opening', 'expiry'])
        ->and(avoucherKinds($other['id']))->toBe([])
        ->and($tester->execute(['--release' => $card['uuid'], '--actor' => 'ann']))->toBe(1)
        ->and($tester->getDisplay())->toContain('owes nothing')
        ->and($tester->execute(['--release' => 'nope', '--actor' => 'ann']))->toBe(1);
});

it('writes the movement of the automatic release, dated at the expiry, with the person as actor, once', function () {
    $card = avoucherExpired();
    $movement = app(Expiries::class)->release($card['uuid'], 5000, '2026-12-01', 'mcp:5');
    $opening = (int) DB::table('avoucher_liability_movements')->where('kind', 'opening')->value('id');

    expect($movement->kind)->toBe('expiry')
        ->and((int) $movement->amount_minor)->toBe(-5000)
        ->and((int) $movement->liability_minor)->toBe(0)
        ->and($movement->actor)->toBe('mcp:5')
        ->and((string) $movement->occurred_at)->toStartWith('2026-12-01 09:00:00')
        ->and($movement->reference)->toBe('expiry:' . $card['uuid'] . ':0')
        ->and($opening)->toBeGreaterThan(0)
        ->and((int) avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(app(Journal::class)->forCode($card['id'])[1]['action'])->toBe('expiry_released')
        // No reason was given, so none is made up.
        ->and(app(Journal::class)->forCode($card['id'])[1]['data'])->toBe(['amount_minor' => 5000, 'currency' => 'EUR']);

    expect(avoucherRefusal(fn () => app(Expiries::class)->release($card['uuid'], 5000, '2026-12-01', 'mcp:6'))->kind)->toBe(ExpiryRefused::CONFLICT)
        ->and(DB::table('avoucher_liability_movements')->where('kind', 'expiry')->count())->toBe(1)
        ->and(DB::table('avoucher_journal')->where('action', 'expiry_released')->count())->toBe(1);
});

it('keeps releases made before the setting changed and asks for money credited back later', function () {
    $this->app = avoucherBoot(['accounting.expiry_release' => 'automatic']);
    $card = avoucherExpired();
    avoucherExpiresAt($card['id'], '2027-01-01 00:00:00');
    $redemption = avoucherSpend($card['id'], 2000);
    avoucherExpiresAt($card['id'], '2026-12-01 09:00:00');
    expect(app(Expiries::class)->sweep())->toBe(1);

    $manual = new Expiries(app(LiabilityLedger::class), app(Journal::class));
    expect($manual->sweep())->toBe(0)
        ->and(avoucherKinds($card['id']))->toBe(['opening', 'redemption', 'expiry']);

    app(GiftCardBalance::class)->credit($redemption, null, 'late-cancel', 'mgr:1');

    // Owes what came back, not its whole balance.
    expect((int) avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and($manual->quote($card['uuid']))->toMatchArray(['owed_minor' => 2000, 'owed' => '20.00 EUR', 'expired_on' => '2026-12-01'])
        ->and((int) $manual->release($card['uuid'], 2000, '2026-12-01', 'mgr:1')->amount_minor)->toBe(-2000);
});

it('releases nothing of a card extended after it was listed', function () {
    $card = avoucherExpired();
    app(Expiries::class)->quote($card['uuid']);
    avoucherExpiresAt($card['id'], '2027-12-31 00:00:00');

    expect(avoucherRefusal(fn () => app(Expiries::class)->release($card['uuid'], 5000, '2026-12-01', 'mgr:1'))->getMessage())->toContain('has not expired')
        ->and(avoucherKinds($card['id']))->toBe([]);

    // Never released, so it pays as before without a reinstatement.
    avoucherSpend($card['id'], 1000);
    expect(avoucherKinds($card['id']))->toBe(['opening', 'redemption']);
});

it('releases nothing when the card was partly spent meanwhile, until the new amount is confirmed', function () {
    $card = avoucherExpired();
    $shown = app(Expiries::class)->quote($card['uuid'])['owed_minor'];
    avoucherExpiresAt($card['id'], '2026-12-22 11:00:00');
    avoucherSpend($card['id'], 1500);
    avoucherExpiresAt($card['id'], '2026-12-01 09:00:00');

    expect(avoucherRefusal(fn () => app(Expiries::class)->release($card['uuid'], $shown, '2026-12-01', 'mgr:1'))->getMessage())->toContain('owes 35.00 EUR')->toContain('50.00 EUR')
        ->and(avoucherKinds($card['id']))->toBe(['opening', 'redemption'])
        ->and(DB::table('avoucher_journal')->where('action', 'expiry_released')->count())->toBe(0)
        ->and((int) app(Expiries::class)->release($card['uuid'], 3500, '2026-12-01', 'mgr:1')->amount_minor)->toBe(-3500);
});

it('releases nothing when the expiry day changed within the past, until the new day is confirmed', function () {
    AvoucherTestCore::$manager = 5;
    AvoucherTestCore::$permissions = [Permissions::VIEW, Permissions::MANAGE];
    $_SESSION['mgrRole'] = 2;
    $card = avoucherExpired();
    $release = static fn (array $args) => VoucherTab::operations(Illuminate\Container\Container::getInstance())->giftcardRelease(['card' => $card['uuid']] + $args);
    $shown = avoucherReleaseRefusal(fn () => $release([]))->extra['release'];
    avoucherExpiresAt($card['id'], '2026-11-20 09:00:00');
    $confirm = ['confirm' => true, 'amount_minor' => $shown['owed_minor']];

    $refused = avoucherReleaseRefusal(fn () => $release($confirm + ['expired_on' => $shown['expired_on']]));
    expect($refused->error)->toBe('avoucher.conflict')
        ->and($refused->getMessage())->toContain('expired on 2026-11-20')->toContain('2026-12-01')
        ->and(avoucherRefusal(fn () => app(Expiries::class)->release($card['uuid'], 5000, '2026-12-01', 'mgr:1'))->kind)->toBe(ExpiryRefused::CONFLICT)
        ->and(avoucherKinds($card['id']))->toBe([])
        ->and(DB::table('avoucher_journal')->where('action', 'expiry_released')->count())->toBe(0);

    expect($release($confirm + ['expired_on' => '2026-11-20'])['released_minor'])->toBe(5000)
        ->and((string) DB::table('avoucher_liability_movements')->where('kind', 'expiry')->value('occurred_at'))->toStartWith('2026-11-20');
});

it('refuses a void card and an unknown id', function () {
    $card = avoucherExpired();
    DB::table('avoucher_codes')->where('id', $card['id'])->update(['status' => 'void']);

    expect(avoucherRefusal(fn () => app(Expiries::class)->release($card['uuid'], 5000, '2026-12-01', 'mgr:1'))->getMessage())->toContain('is void')
        ->and(avoucherRefusal(fn () => app(Expiries::class)->quote('0192a4f0-7c1e-7d3a-9b1e-000000000000'))->kind)->toBe(ExpiryRefused::NOT_FOUND);
});

it('lists through the manager tools and lets only a person release the confirmed amount', function () {
    AvoucherTestCore::$manager = 5;
    AvoucherTestCore::$permissions = [Permissions::VIEW, Permissions::MANAGE];
    $_SESSION['mgrRole'] = 2;
    $cards = array_map(static fn () => avoucherExpired(), range(1, 21));
    avoucherCard();
    $call = static function (string $class, array $args): array {
        $response = (new $class())->handle(new Laravel\Mcp\Request($args));

        return $response instanceof Laravel\Mcp\ResponseFactory ? $response->getStructuredContent() : json_decode($response->text, true);
    };

    $list = $call(Tools\GiftCardsTool::class, ['expired' => true, 'journal' => false]);
    expect($list)->toMatchArray(['truncated' => true, 'page' => 1, 'expired_owing' => 21, 'expiry_release' => 'manual'])
        ->and($list['cards'])->toHaveCount(20)
        ->and($list['cards'][0])->toMatchArray(['id' => $cards[0]['uuid'], 'owed_minor' => 5000, 'owed' => '50.00 EUR', 'liability_minor' => null])
        ->and($list['cards'][0]['expires_at'])->toStartWith('2026-12-01')
        ->and(array_column($call(Tools\GiftCardsTool::class, ['expired' => true, 'page' => 2])['cards'], 'id'))->toBe([$cards[20]['uuid']])
        ->and($call(Tools\GiftCardsTool::class, ['expired' => true, 'review' => true])['error'])->toBe('invalid');

    $card = ['card' => $cards[0]['uuid']];
    $release = static fn (array $args) => VoucherTab::operations(Illuminate\Container\Container::getInstance())->giftcardRelease($args);
    $refusal = static fn (array $args) => avoucherReleaseRefusal(fn () => $release($args));
    $ask = $refusal($card);
    expect($ask->error)->toBe('invalid')
        ->and($ask->getMessage())->toContain('50.00 EUR')->toContain('2026-12-01')->toContain('****-')
        ->and($ask->extra['release']['owed_minor'])->toBe(5000)
        ->and($ask->getMessage())->toContain('expired_on=2026-12-01')
        ->and($refusal($card + ['confirm' => true])->error)->toBe('invalid')
        ->and($refusal($card + ['confirm' => true, 'amount_minor' => 5000])->error)->toBe('invalid')
        ->and($refusal($card + ['confirm' => true, 'amount_minor' => 4999, 'expired_on' => '2026-12-01'])->error)->toBe('avoucher.conflict')
        ->and(DB::table('avoucher_liability_movements')->count())->toBe(0);

    $done = $release($card + ['confirm' => true, 'amount_minor' => 5000, 'expired_on' => '2026-12-01', 'reason' => 'Accountant agreed, card ABCD-EFGH-JKLM-NPQR']);
    expect($done['released_minor'])->toBe(5000)
        ->and($done['card'])->toMatchArray(['liability_minor' => 0, 'balance_minor' => 5000])
        ->and(end($done['card']['journal']))->toMatchArray(['action' => 'expiry_released', 'actor' => 'manager:5'])
        ->and(end($done['card']['journal'])['data']['reason'])->toContain('Accountant agreed')->not->toContain('ABCD-EFGH')
        ->and(DB::table('avoucher_liability_movements')->where('kind', 'expiry')->value('actor'))->toBe('manager:5')
        ->and($refusal($card + ['confirm' => true, 'amount_minor' => 5000, 'expired_on' => '2026-12-01'])->error)->toBe('avoucher.conflict')
        ->and($call(Tools\GiftCardsTool::class, ['expired' => true])['expired_owing'])->toBe(20);

    AvoucherTestCore::$permissions = [Permissions::VIEW];
    expect($refusal(['card' => $cards[1]['uuid'], 'confirm' => true, 'amount_minor' => 5000, 'expired_on' => '2026-12-01'])->error)->toBe('forbidden')
        ->and($call(Tools\GiftCardReleaseTool::class, ['card' => $cards[1]['uuid']])['error'])->toBe('forbidden');
});
