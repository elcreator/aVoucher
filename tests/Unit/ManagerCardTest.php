<?php

use Carbon\Carbon;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aVoucher\Accounting\Expiries;
use Elcreator\aVoucher\Accounting\LiabilityLedger;
use Elcreator\aVoucher\Accounting\Treatments;
use Elcreator\aVoucher\Admin\Operations;
use Elcreator\aVoucher\GiftCards\GiftCardVoids;
use Elcreator\aVoucher\Manager\VoucherTab;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Finding one card on the manager page, voiding it and deciding its treatment. */
const AVOUCHER_CARD_VALID = '2027-12-01 09:00:00';

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 10:00:00');
    $this->app = avoucherPageBoot();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** @return array{id: int, uuid: string, code: string} a valid card whose code ends with `last4` */
function avoucherFoundCard(string $last4 = 'WP4C', int $minor = 5000, string $environment = 'live'): array
{
    $card = avoucherPageCard($minor, AVOUCHER_CARD_VALID, $environment);
    DB::table('avoucher_codes')->where('id', $card['id'])->update(['code_last4' => $last4]);

    return $card;
}

/** The form of the opened card as the page shows it, filled in. */
function avoucherCardForm(string $path, string $uuid, array $change = [], array $query = []): array
{
    $html = avoucherPage(['card' => $uuid] + $query);
    expect($html)->toContain("cards/{$path}\"");
    $form = explode('</form>', explode("cards/{$path}\"", $html)[1])[0];
    preg_match_all('/<input type="hidden" name="([a-z_]+)" value="([^"]*)">/', $form, $m);
    $hidden = array_map('html_entity_decode', array_combine($m[1], $m[2]));
    expect($hidden['_token'])->toBe('csrf-demo');

    return $change + $hidden + ($path === 'void' ? ['reason' => 'Sold by mistake', 'confirm' => '1']
        : ['treatment' => 'multi_purpose', 'from' => '2026-12-22', 'reason' => 'Accountant decided']);
}

function avoucherCardStatus(array $card): string
{
    return (string) DB::table('avoucher_codes')->where('id', $card['id'])->value('status');
}

function avoucherCardJournal(array $card, string $action): array
{
    return DB::table('avoucher_journal')->where('code_id', $card['id'])->where('action', $action)->get()->all();
}

// ---------------------------------------------------------------- finding

it('finds cards by the last 4 characters or the id and shows all that fit, never choosing one', function () {
    $live = avoucherFoundCard();
    $test = avoucherFoundCard('WP4C', 700, 'test');
    avoucherFoundCard('ZZZZ', 9900);
    DB::table('avoucher_gift_cards')->where('code_id', $test['id'])->update(['order_local_id' => '901', 'balance_minor' => 300]);

    expect(avoucherPageQuery(avoucherPagePost('cards/find', ['find' => ' wp4c '])))->toBe(['tab' => 'vouchers', 'last4' => 'WP4C'])
        ->and(avoucherPageQuery(avoucherPagePost('cards/find', ['find' => '****-WP4C'])))->toBe(['tab' => 'vouchers', 'last4' => 'WP4C'])
        ->and(avoucherPageQuery(avoucherPagePost('cards/find', ['find' => strtoupper($live['uuid'])])))->toBe(['tab' => 'vouchers', 'card' => $live['uuid']]);

    $html = avoucherPage(['last4' => 'WP4C']);
    expect($html)->toContain('Cards that end with WP4C, oldest first: 2')->toContain('50.00 EUR')->toContain('7.00 EUR')->toContain('<td>901</td>')
        ->toContain('<td>2026-12-22</td>')->toContain('Unused')->toContain('Partly spent')->toContain('>Live<')->toContain('>Test<')
        ->toContain($live['uuid'])->toContain($test['uuid'])
        ->not->toContain('99.00')->not->toContain('id="card"')->not->toContain('cards/void')->not->toContain($live['code'])->not->toContain('aVoucher::global');

    // One match is not opened by itself either.
    expect(avoucherPage(['last4' => 'ZZZZ']))->toContain('99.00 EUR')->not->toContain('id="card"')
        ->and(avoucherPage(['last4' => 'AAAA']))->toContain('No card ends with AAAA.')
        ->and(avoucherPage(['card' => '0192a4f0-7c1e-7d3a-9b1e-000000000000']))->toContain('There is no gift card with this id.')
        ->and(avoucherPage(['card' => $test['uuid']]))->toContain('Card ****-WP4C of order 901 <span class="af-badge">Test</span>')
        ->toContain('Balance: 3.00 EUR')->toContain('Valid until: 2027-12-01')->not->toContain('aVoucher::global')
        // A promo code is no gift card.
        ->and(DB::table('avoucher_codes')->where('id', $live['id'])->update(['type' => 'promo']))->toBe(1)
        ->and(avoucherPage(['card' => $live['uuid']]))->toContain('There is no gift card with this id.');
});

it('pages the cards found, says how many there are, and shows the last page when the asked one is empty', function () {
    foreach (range(1, 21) as $n) {
        $last = avoucherFoundCard('WP4C', $n * 100);
    }

    expect(avoucherPage(['last4' => 'WP4C']))->toContain('oldest first: 21')->toContain('Page 1 of 2')->toContain('found_page=2')->toContain('20.00 EUR')->not->toContain('21.00 EUR')
        ->and(avoucherPage(['last4' => 'WP4C', 'found_page' => '2']))->toContain('21.00 EUR')->toContain($last['uuid'])->not->toContain('20.00 EUR')
        ->and(avoucherPage(['last4' => 'WP4C', 'found_page' => '9']))->toContain('Page 2 of 2')->toContain('21.00 EUR')
        ->and(VoucherTab::operations($this->app)->giftcards(['last4' => 'WP4C']))->toMatchArray(['page' => 1, 'found' => 21, 'truncated' => true])
        ->and(VoucherTab::operations($this->app)->giftcards(['last4' => 'WP4C', 'page' => 2]))->toMatchArray(['page' => 2, 'found' => 21, 'truncated' => false])
        ->and(VoucherTab::operations($this->app)->giftcards(['last4' => 'WP4C', 'environment' => 'test']))->toMatchArray(['cards' => [], 'found' => 0]);

    // A card on the second page keeps its place in the list after the change.
    $form = avoucherCardForm('void', $last['uuid'], [], ['last4' => 'WP4C', 'found_page' => '2']);
    expect(avoucherPageQuery(avoucherPagePost('cards/void', $form)))->toBe(['tab' => 'vouchers', 'card' => $last['uuid'], 'last4' => 'WP4C', 'found_page' => '2'])
        ->and(avoucherCardStatus($last))->toBe('void')
        ->and(DB::table('avoucher_codes')->where('status', 'void')->count())->toBe(1);
});

it('accepts no full code and repeats none in the page, a link, a form or a redirect', function () {
    $card = avoucherFoundCard();
    $plain = str_replace('-', '', $card['code']);

    foreach ([$card['code'], $plain, strtolower($card['code']), 'TEST-' . $card['code']] as $code) {
        $back = http_build_query(array_fill_keys(VoucherTab::FILTERS, $code));
        $response = avoucherPagePost('cards/find', ['find' => $code, 'return' => $back]);
        $html = avoucherPage(avoucherPageQuery($response));

        expect($response->getTargetUrl())->not->toContain($code)
            ->and(json_encode($_SESSION))->not->toContain($code)
            ->and($html)->toContain('never the whole code')->not->toContain($code)->not->toContain('id="card"')
            ->and(avoucherPage(array_fill_keys(VoucherTab::FILTERS, $code)))->not->toContain($code);

        // As the card of a form, and in a reason.
        $form = avoucherCardForm('void', $card['uuid'], ['confirm' => '', 'reason' => "code {$code}", 'return' => $back]);
        expect(avoucherPagePost('cards/void', $form)->getTargetUrl())->not->toContain($code)
            ->and(avoucherPage(['card' => $card['uuid']]))->toContain('value="code [code]"')->not->toContain($code)
            ->and(avoucherPagePost('cards/void', ['card' => $code] + $form)->getTargetUrl())->not->toContain($code)
            ->and(json_encode($_SESSION))->not->toContain($code)
            ->and(avoucherPage())->not->toContain($code);

        avoucherPagePost('cards/classify', avoucherCardForm('classify', $card['uuid'], ['from' => $code, 'treatment' => $code]));
        expect(json_encode($_SESSION))->not->toContain($code)
            ->and(avoucherPage(['card' => $card['uuid']]))->not->toContain($code);

        try {
            VoucherTab::operations($this->app)->giftcards(['card' => $code]);
            $this->fail('A code was accepted.');
        } catch (AdminFailure $e) {
            expect($e->getMessage())->not->toContain($code);
        }
    }
});

it('lets a viewer find a card without the forms, and refuses what is posted', function () {
    $card = avoucherFoundCard();
    $void = avoucherCardForm('void', $card['uuid']);
    $classify = avoucherCardForm('classify', $card['uuid']);
    avoucherPageManager(Permissions::VIEW);

    expect(avoucherPageQuery(avoucherPagePost('cards/find', ['find' => 'WP4C'])))->toHaveKey('last4')
        ->and(avoucherPage(['last4' => 'WP4C', 'card' => $card['uuid']]))->toContain('Card ****-WP4C of order 900')->not->toContain('cards/void')->not->toContain('cards/classify');

    foreach (['void' => $void, 'classify' => $classify] as $path => $form) {
        avoucherPagePost('cards/' . $path, $form);
        expect(avoucherPage())->toContain('you need the permission afina_manage');
    }

    avoucherPageManager();
    expect(avoucherPageQuery(avoucherPagePost('cards/find', ['find' => 'WP4C'])))->toBe(['tab' => 'vouchers'])
        ->and(avoucherCardStatus($card))->toBe('active')
        ->and(DB::table('avoucher_card_treatments')->count())->toBe(0);
});

it('has an index for the search, added once', function () {
    $migration = require avoucherPath('database/migrations/2027_01_01_000001_add_avoucher_last4_index.php');
    expect(Schema::hasIndex('avoucher_codes', ['code_last4']))->toBeTrue();

    Schema::table('avoucher_codes', static fn ($table) => $table->dropIndex('avoucher_codes_last4'));
    $migration->up();
    $migration->up();
    $migration->down();

    expect(Schema::hasIndex('avoucher_codes', 'avoucher_codes_last4'))->toBeTrue();
});

// ---------------------------------------------------------------- voiding

it('voids one unused card after a confirmation that names it and the amount, once', function () {
    $card = avoucherFoundCard();
    $other = avoucherFoundCard();

    expect(avoucherPage(['card' => $card['uuid']]))->toContain('Void the card ****-WP4C with 50.00 EUR on it. This cannot be undone.')
        ->not->toContain('This card has expired. Voiding')
        ->toContain('Voiding gives no money back and changes no order, invoice or other document');

    $form = avoucherCardForm('void', $card['uuid']);
    expect(avoucherPageQuery(avoucherPagePost('cards/void', $form)))->toBe(['tab' => 'vouchers', 'card' => $card['uuid']])
        ->and(avoucherPage(['card' => $card['uuid']]))->toContain('The card ****-WP4C with 50.00 EUR is void. No money was given back')
        ->toContain('This card is void already.')->not->toContain('cards/void')->toContain('cards/classify');

    // Sent again, as by a second click.
    avoucherPagePost('cards/void', $form);
    expect(avoucherPage())->toContain('Nothing was changed.')->toContain('void already')
        ->and(avoucherCardJournal($card, 'voided'))->toHaveCount(1)
        ->and(avoucherCardJournal($card, 'voided')[0]->actor)->toBe('manager:5')
        ->and(avoucherCardJournal($card, 'voided')[0]->data)->toContain('Sold by mistake')
        ->and(DB::table('avoucher_liability_movements')->where('kind', 'void')->pluck('amount_minor')->map('intval')->all())->toBe([-5000])
        ->and(avoucherCardStatus($other))->toBe('active');
});

it('voids nothing without the tick, a reason or the amounts shown', function (array $change, string $says) {
    $card = avoucherFoundCard();
    $query = avoucherPageQuery(avoucherPagePost('cards/void', avoucherCardForm('void', $card['uuid'], $change)));

    expect($query)->toBe(['tab' => 'vouchers', 'card' => $card['uuid']])
        ->and(avoucherPage($query))->toContain($says)
        ->and(avoucherCardStatus($card))->toBe('active')
        ->and(DB::table('avoucher_liability_movements')->count())->toBe(0);
})->with([
    'no tick' => [['confirm' => ''], 'tick the confirmation'],
    'no reason' => [['reason' => ''], 'a reason of at most'],
    'no amount' => [['amount_minor' => ''], 'the form is incomplete'],
    'no owed amount' => [['owed_minor' => '-1'], 'the form is incomplete'],
    'another amount' => [['amount_minor' => '4000'], 'the card changed after the page was opened'],
]);

it('voids nothing when the card changed between the form and the click', function (Closure $meanwhile, string $says) {
    $card = avoucherFoundCard();
    $form = avoucherCardForm('void', $card['uuid']);
    $meanwhile($card);
    $status = avoucherCardStatus($card);
    $movements = DB::table('avoucher_liability_movements')->count();
    avoucherPagePost('cards/void', $form);

    expect(avoucherPage(['card' => $card['uuid']]))->toContain($says)
        ->and(avoucherCardStatus($card))->toBe($status)
        ->and(DB::table('avoucher_liability_movements')->count())->toBe($movements)
        ->and(DB::table('avoucher_liability_movements')->where('kind', 'void')->count())->toBe(0);
})->with([
    'a checkout took it' => [fn (array $card) => DB::table('avoucher_gift_cards')->where('code_id', $card['id'])->update(['held_minor' => 5000]), 'A checkout in progress holds this card'],
    'it was spent' => [fn (array $card) => DB::table('avoucher_gift_cards')->where('code_id', $card['id'])->update(['balance_minor' => 100]), 'only an unused card is voided here'],
    'its value was corrected by hand' => [fn (array $card) => DB::table('avoucher_gift_cards')->where('code_id', $card['id'])->update(['balance_minor' => 100, 'amount_minor' => 100]), 'Void the card ****-WP4C with 1.00 EUR'],
    'its order was refunded' => [fn () => app(GiftCardVoids::class)->voidUnused('scommerce', '900', 'live', 'shop', 'refunded'), 'void already'],
]);

it('shows what an expired and released card owes, and refuses when the release came after the form', function () {
    $card = avoucherPageCard();
    expect(avoucherPage(['card' => $card['uuid']]))->toContain('This card has expired. Voiding')->toContain('release=' . $card['uuid']);
    $form = avoucherCardForm('void', $card['uuid']);
    expect($form)->toMatchArray(['amount_minor' => '5000', 'owed_minor' => '5000']);
    app(Expiries::class)->release($card['uuid'], 5000, '2026-12-01', 'manager:6', 'Accountant');
    avoucherPagePost('cards/void', $form);

    expect(avoucherCardStatus($card))->toBe('active')
        ->and(avoucherPage(['card' => $card['uuid']]))->toContain('the card changed after the page was opened')->toContain('The books show 0.00 EUR owed for this card, not 50.00 EUR')
        ->not->toContain('This card has expired. Voiding');

    avoucherPagePost('cards/void', avoucherCardForm('void', $card['uuid']));
    expect(avoucherCardStatus($card))->toBe('void')
        ->and(DB::table('avoucher_liability_movements')->where('kind', 'void')->count())->toBe(0);
});

it('leaves no half of a change when the write of its movement fails', function (string $path, string $table) {
    $card = avoucherFoundCard();
    app(LiabilityLedger::class)->record($card['id'], 'issue', 5000, 'issue:' . $card['uuid'], 0);
    $form = avoucherCardForm($path, $card['uuid']);
    $fail = true;
    DB::listen(static function ($query) use (&$fail): void {
        if ($fail && str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'avoucher_liability_movements')) {
            throw new RuntimeException('connection lost');
        }
    });

    expect(fn () => avoucherPagePost('cards/' . $path, $form))->toThrow('connection lost')
        ->and(avoucherCardStatus($card))->toBe('active')
        ->and(DB::table('avoucher_journal')->whereIn('action', ['voided', 'classified'])->count())->toBe(0)
        ->and(DB::table('avoucher_card_treatments')->count())->toBe(0);

    // The same form again completes it.
    $fail = false;
    avoucherPagePost('cards/' . $path, $form);
    expect(DB::table('avoucher_liability_movements')->where('kind', $table)->count())->toBe(1);
})->with([['void', 'void'], ['classify', 'classification']]);

// ---------------------------------------------------------------- classifying

it('decides the treatment of one card from a day on, and asks for a confirmation to change it', function () {
    $card = avoucherFoundCard();
    $other = avoucherFoundCard();
    app(LiabilityLedger::class)->record($card['id'], 'issue', 5000, 'issue:' . $card['uuid'], 0);
    $html = avoucherPage(['card' => $card['uuid']]);
    expect($html)->toContain('Entries already recorded with a treatment keep it.')->toContain('name="from" required min="2026-12-22" value="2026-12-22"')->not->toContain('Change the treatment of the card');

    $form = avoucherCardForm('classify', $card['uuid']);
    expect(avoucherPageQuery(avoucherPagePost('cards/classify', $form)))->toBe(['tab' => 'vouchers', 'card' => $card['uuid']])
        ->and(avoucherPage(['card' => $card['uuid']]))->toContain('The treatment of the card ****-WP4C was saved.')->toContain('Treatment: Multi-purpose voucher (First day: 2026-12-22)')
        ->toContain('Change the treatment of the card ****-WP4C, which is now: Multi-purpose voucher.');

    // Sent again, as by a second click.
    avoucherPagePost('cards/classify', $form);
    expect(avoucherPage())->toContain('the card changed after the page was opened')
        ->and(app(Treatments::class)->history($card['id']))->toHaveCount(1);

    // Movements recorded from now on carry the treatment; a later change leaves them.
    app(LiabilityLedger::class)->record($card['id'], 'redemption', -1000, 'redemption:1', 5000);
    $change = ['treatment' => 'single_purpose'];
    avoucherPagePost('cards/classify', avoucherCardForm('classify', $card['uuid'], $change));
    expect(avoucherPage(['card' => $card['uuid']]))->toContain('tick the confirmation')->toContain('<option value="single_purpose"  selected')
        ->and(app(Treatments::class)->latest($card['id'])->treatment)->toBe('multi_purpose');

    avoucherPagePost('cards/classify', avoucherCardForm('classify', $card['uuid'], $change + ['confirm' => '1']));
    $movements = array_column(app(LiabilityLedger::class)->forCard($card['id']), 'treatment', 'kind');
    expect(app(Treatments::class)->latest($card['id'])->treatment)->toBe('single_purpose')
        ->and($movements)->toMatchArray(['issue' => 'multi_purpose', 'redemption' => 'multi_purpose', 'classification' => 'single_purpose'])
        ->and(avoucherCardJournal($card, 'classified'))->toHaveCount(2)
        ->and(avoucherCardJournal($card, 'classified')[1]->actor)->toBe('manager:5')
        ->and(app(Treatments::class)->latest($other['id'])->known())->toBeFalse();
});

it('classifies nothing when somebody decided the card after the form was shown, confirmed or not', function () {
    $card = avoucherFoundCard();
    $undecided = avoucherCardForm('classify', $card['uuid'], ['confirm' => '1']);
    app(Treatments::class)->classify($card['id'], 'promotional', '2026-12-22', 'shop', 'Other', 'manager:6');
    $promotional = avoucherCardForm('classify', $card['uuid'], ['confirm' => '1']);
    avoucherPagePost('cards/classify', $undecided);
    expect(avoucherPage())->toContain('the card changed after the page was opened');

    app(Treatments::class)->classify($card['id'], 'customer_credit', '2026-12-22', 'shop', 'Other', 'manager:6');
    avoucherPagePost('cards/classify', $promotional);

    expect(avoucherPage())->toContain('the card changed after the page was opened')
        ->and(app(Treatments::class)->latest($card['id'])->treatment)->toBe('customer_credit')
        ->and(app(Treatments::class)->history($card['id']))->toHaveCount(2);
});

it('classifies nothing with a wrong field, and gives the form back to this card only', function (array $change, string $says) {
    $card = avoucherFoundCard();
    avoucherPagePost('cards/classify', avoucherCardForm('classify', $card['uuid'], $change));
    $html = avoucherPage(['card' => $card['uuid']]);
    [$own, $rule] = explode('treatments/approve', $html);

    expect($html)->toContain($says)
        // In the form it came from, not in the one that voids the card.
        ->and(substr_count($own, 'value="Accountant decided"'))->toBe(isset($change['reason']) ? 0 : 1)
        ->and($rule)->not->toContain('Accountant decided')->not->toContain(' selected')
        ->and(DB::table('avoucher_card_treatments')->count())->toBe(0);
})->with([
    'no treatment' => [['treatment' => ''], 'choose a treatment'],
    'not decided' => [['treatment' => 'unknown'], 'choose a treatment'],
    'before the issue day' => [['from' => '2026-12-21'], 'not before the day the card was issued'],
    'no day' => [['from' => '2026-02-31'], 'not before the day the card was issued'],
    'no reason' => [['reason' => ''], 'a reason of at most'],
]);

it('shows the issue day in the zone of the card, after the site moved too', function () {
    avoucherZone('Pacific/Auckland');
    Carbon::setTestNow(Carbon::parse('2026-12-22 23:30:00', 'UTC'));
    $card = avoucherFoundCard();
    avoucherZone('America/Los_Angeles');

    try {
        expect(avoucherPage(['card' => $card['uuid']]))->toContain('Issued on: 2026-12-23')->toContain('min="2026-12-23"');
    } finally {
        date_default_timezone_set('UTC');
    }
});
