<?php

use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aVoucher\Codes\CodeGenerator;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeType;
use Elcreator\aVoucher\Storefront\CodesSnippet;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = avoucherBoot();
});

/** The clear codes of the order, as the buyer sees them. */
function avoucherCodesOf(string $orderId = '1001'): array
{
    return array_column(app(Elcreator\aVoucher\Storefront\Storefront::class)->thankYou(['orderNumber' => $orderId])['cards'], 'code');
}

it('issues two unique 25 EUR cards for 2x GIFT-25, emails them and shows them on the order page', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25', '2')]));

    $outcome = avoucherDeliver($this->app, avoucherCapture());

    expect($outcome->kind)->toBe('succeeded')
        ->and($outcome->receipt)->toBe(['issued' => 2, 'existing' => 0, 'mailed' => 2]);

    $cards = DB::table('avoucher_gift_cards')->orderBy('unit_index')->get();
    expect($cards)->toHaveCount(2)
        ->and($cards->pluck('amount_minor')->all())->toBe([2500, 2500])
        ->and($cards->pluck('balance_minor')->all())->toBe([2500, 2500])
        ->and($cards->pluck('currency')->unique()->all())->toBe(['EUR'])
        ->and($cards->pluck('unit_index')->all())->toBe([1, 2]);

    $codes = avoucherCodesOf();
    expect($codes)->toHaveCount(2)
        ->and($codes[0])->not->toBe($codes[1])
        ->and($codes[0])->toMatch('/^[2-9A-HJ-NP-Z]{4}(-[2-9A-HJ-NP-Z]{4}){3}$/');

    $mails = avoucherMailer($this->app)->sent;
    expect($mails)->toHaveCount(1)
        ->and($mails[0]['to'])->toBe('buyer@example.test')
        ->and($mails[0]['subject'])->toBe('Your gift card from Demo Shop')
        ->and($mails[0]['html'])->toContain($codes[0])->toContain($codes[1])->toContain('25.00 EUR')
        ->and($mails[0]['html'])->toContain('https://shop.example.test/avoucher/codes/');

    $_SESSION['orderNumber'] = 1001;
    $page = $this->app->make(CodesSnippet::class)([]);
    expect($page)->toContain($codes[0])->toContain($codes[1])->toContain('Your gift cards')->not->toContain('Test card');
});

it('issues no new code and sends no new email when the event is delivered again', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25', '2')]));
    $event = avoucherCapture();

    avoucherDeliver($this->app, $event);
    $before = avoucherCodesOf();
    $again = avoucherDeliver($this->app, $event);
    // A second capture webhook of the same order (another event id) is a repeat as well.
    $other = avoucherDeliver($this->app, avoucherCapture());

    expect($again->receipt)->toBe(['issued' => 0, 'existing' => 2, 'mailed' => 0])
        ->and($other->receipt)->toBe(['issued' => 0, 'existing' => 2, 'mailed' => 0])
        ->and(DB::table('avoucher_codes')->count())->toBe(2)
        ->and(avoucherCodesOf())->toBe($before)
        ->and(avoucherMailer($this->app)->sent)->toHaveCount(1);
});

it('issues codes only for the gift card lines of a mixed order', function () {
    avoucherShop($this->app, avoucherOrder([
        avoucherLine('MUG-1', '3', 1200, 'EUR', true, 11),
        avoucherLine('GIFT-50', '1', 5000),
        avoucherLine('EBOOK-1', '1', 900, 'EUR', false, 12),
    ]));

    $outcome = avoucherDeliver($this->app, avoucherCapture());

    expect($outcome->receipt['issued'])->toBe(1)
        ->and(DB::table('avoucher_gift_cards')->pluck('amount_minor')->all())->toBe([5000])
        ->and(DB::table('avoucher_gift_cards')->value('line_key'))->toBe('10:0:GIFT-50');
});

it('recognises a gift card by the variant or product SKU, case-insensitively', function () {
    $variant = new Elcreator\aFina\Commerce\OrderLine('10:3', 10, 3, 'gift-25', 'GIFTCARD', 'Gift card', '1',
        new Elcreator\aFina\Events\Money(2500, 'EUR'), new Elcreator\aFina\Events\Money(2500, 'EUR'), false, false);
    avoucherShop($this->app, avoucherOrder([$variant]));

    expect(avoucherDeliver($this->app, avoucherCapture())->receipt['issued'])->toBe(1);
});

it('issues test cards for a test payment, marked and not usable in live', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')], '1001', 'test'));

    $live = avoucherDeliver($this->app, avoucherCapture('1001', 'test'));
    $test = avoucherDeliver($this->app, avoucherCapture('1001', 'test'), AVOUCHER_TEST);

    expect($live->receipt)->toBe(['skipped' => 'other_environment'])
        ->and($test->receipt['issued'])->toBe(1)
        ->and(DB::table('avoucher_codes')->value('environment'))->toBe('test');

    $code = avoucherCodesOf()[0];
    $codes = $this->app->make(CodeRepository::class);

    expect($code)->toStartWith('TEST-')
        ->and($codes->findUsable($code, CodeType::GIFT_CARD, 'live'))->toBeNull()
        ->and($codes->findUsable($code, CodeType::GIFT_CARD, 'test'))->not->toBeNull()
        ->and(avoucherMailer($this->app)->sent[0]['html'])->toContain('Test card');
});

it('does not route a test payment to the live consumer at all', function () {
    $registry = $this->app->make(Elcreator\aFina\Events\SubscriptionRegistry::class);

    expect($registry->consumersFor(avoucherCapture('1001', 'test')))->toBe([AVOUCHER_TEST])
        ->and($registry->consumersFor(avoucherCapture('1001', 'live')))->toBe([AVOUCHER_LIVE]);
});

it('refuses a test order paid with a live payment', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')], '1001', 'test'));

    $e = avoucherCaught(fn () => avoucherDeliver($this->app, avoucherCapture('1001', 'live')));

    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith('ENVIRONMENT_MISMATCH:')
        ->and(DB::table('avoucher_codes')->count())->toBe(0);
});

it('does not issue on a deposit, only on a full payment', function () {
    $shop = avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]));

    expect(avoucherDeliver($this->app, avoucherCapture('1001', 'live', 'deposit'))->receipt)->toBe(['skipped' => 'not_a_trigger'])
        ->and($shop->loads)->toBe(0)
        ->and(avoucherDeliver($this->app, avoucherCapture('1001', 'live', 'manual'))->receipt['issued'])->toBe(1);
});

it('refuses lines with a clear delivery error code and still issues the valid ones', function (array $line, string $code) {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-50', '1', 5000, 'EUR', false, 20), avoucherLine(...$line)]));

    $e = avoucherCaught(fn () => avoucherDeliver($this->app, avoucherCapture()));

    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith($code . ':')
        ->and($e->getMessage())->toContain('[line:')->toContain('Issued 1')
        ->and($e->remedy)->toBe('aVoucher::global.error_' . strtolower($code))
        ->and((require avoucherPath('lang/en/global.php')))->toHaveKey('error_' . strtolower($code))
        ->and(DB::table('avoucher_gift_cards')->pluck('amount_minor')->all())->toBe([5000])
        ->and(avoucherMailer($this->app)->sent)->toHaveCount(1);
})->with([
    'currency differs from the order' => [['GIFT-25', '1', 2500, 'USD'], 'GIFT_CARD_CURRENCY_MISMATCH'],
    'unknown product' => [['GIFT-25', '1', 2500, 'EUR', false, 0], 'GIFT_CARD_UNKNOWN_PRODUCT'],
    'zero amount' => [['GIFT-25', '1', 0], 'GIFT_CARD_ZERO_AMOUNT'],
    'not a virtual product' => [['GIFT-25', '1', 2500, 'EUR', true], 'GIFT_CARD_NOT_VIRTUAL'],
    'fractional quantity' => [['GIFT-25', '1.5'], 'GIFT_CARD_INVALID_QUANTITY'],
    'quantity above the limit' => [['GIFT-25', '51'], 'GIFT_CARD_QUANTITY_LIMIT'],
]);

it('accepts a decimal whole quantity and a shipped gift card when require_virtual is off', function () {
    $app = avoucherBoot(['gift_cards.require_virtual' => false]);
    avoucherShop($app, avoucherOrder([avoucherLine('GIFT-25', '2.000', 2500, 'EUR', true)]));

    expect(avoucherDeliver($app, avoucherCapture())->receipt['issued'])->toBe(2);
});

it('keeps the issued codes and retries only the email when the mail system fails', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25', '2')]));
    avoucherMailer($this->app)->failures = 1;
    $event = avoucherCapture();

    $e = avoucherCaught(fn () => avoucherDeliver($this->app, $event));
    $codes = avoucherCodesOf();
    $retry = avoucherDeliver($this->app, $event);

    expect($e)->toBeInstanceOf(RetryableIntegrationException::class)
        ->and($e->getMessage())->toStartWith('MAIL_FAILED:')
        ->and($retry->receipt)->toBe(['issued' => 0, 'existing' => 2, 'mailed' => 2])
        ->and(avoucherCodesOf())->toBe($codes)
        ->and(avoucherMailer($this->app)->sent)->toHaveCount(1);
});

it('sends the cards to the recipient named at checkout, with the message escaped', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')], '1001', 'live', [
        'email' => 'buyer@example.test',
        'gift_recipient_name' => 'Ann',
        'gift_recipient_email' => 'Ann@Example.test',
        'gift_message' => "Happy birthday <script>alert(1)</script>\nLove",
    ]));

    avoucherDeliver($this->app, avoucherCapture());
    $mail = avoucherMailer($this->app)->sent[0];

    expect($mail['to'])->toBe('ann@example.test')
        ->and($mail['html'])->toContain('Hello Ann,')->toContain('&lt;script&gt;')->not->toContain('<script>')
        ->and(avoucherDatabaseDump())->not->toContain('ann@example.test')->not->toContain('Happy birthday');
});

it('skips the email without an address and still issues', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')], '1001', 'live', ['email' => 'not an address, other@example.test']));

    $outcome = avoucherDeliver($this->app, avoucherCapture());

    expect($outcome->receipt)->toBe(['issued' => 1, 'existing' => 0, 'mailed' => 0])
        ->and(avoucherMailer($this->app)->sent)->toBe([])
        ->and(DB::table('avoucher_journal')->where('action', 'mail_skipped')->count())->toBe(1);
});

it('fails with MINIMISATION_POLICY_MISSING when the operator policy hides the order link', function () {
    $this->app['config']->set(AVOUCHER_RECIPIENTS, [AVOUCHER_LIVE => ['mode' => 'observe']]);
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]));

    $e = avoucherCaught(fn () => avoucherDeliver($this->app, avoucherCapture()));

    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith('MINIMISATION_POLICY_MISSING:');
});

it('fails ORDER_NOT_FOUND permanently for an order the shop does not know', function () {
    avoucherShop($this->app);

    $e = avoucherCaught(fn () => avoucherDeliver($this->app, avoucherCapture('999')));

    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith('ORDER_NOT_FOUND:');
});

it('retries when the order source fails for a moment', function () {
    $this->app->instance(Elcreator\aFina\Commerce\OrderProviderInterface::class, new class implements Elcreator\aFina\Commerce\OrderProviderInterface {
        public function get(string $localId): Elcreator\aFina\Commerce\OrderSnapshot
        {
            throw new RuntimeException('Database is gone.');
        }
    });

    $e = avoucherCaught(fn () => avoucherDeliver($this->app, avoucherCapture()));

    expect($e)->toBeInstanceOf(RetryableIntegrationException::class)
        ->and($e->getMessage())->toStartWith('ORDER_SOURCE_FAILED:');
});

it('keeps codes and emails out of receipts and delivery errors', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25'), avoucherLine('GIFT-50', '1', 0)]));

    $e = avoucherCaught(fn () => avoucherDeliver($this->app, avoucherCapture()));
    $code = CodeGenerator::normalise(avoucherCodesOf()[0]);

    expect(CodeGenerator::normalise($e->getMessage()))->not->toContain($code)
        ->and($e->getMessage())->not->toContain('buyer@example.test');
});

it('sets an expiry when cards are valid for a limited time', function () {
    $app = avoucherBoot(['gift_cards.valid_days' => 365]);
    avoucherShop($app, avoucherOrder([avoucherLine('GIFT-25')]));

    avoucherDeliver($app, avoucherCapture());

    expect(DB::table('avoucher_codes')->value('expires_at'))->not->toBeNull()
        ->and(avoucherMailer($app)->sent[0]['html'])->toContain('Valid until');
});

it('keeps the key when the first issue rolls back, so later codes stay readable', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]));
    DB::statement("CREATE TRIGGER avoucher_abort BEFORE INSERT ON avoucher_gift_cards BEGIN SELECT RAISE(ABORT, 'disk full'); END");

    $e = avoucherCaught(fn () => avoucherDeliver($this->app, avoucherCapture()));

    expect($e)->not->toBeInstanceOf(PermanentIntegrationException::class)
        ->and(DB::table('avoucher_keys')->count())->toBe(1)
        ->and(DB::table('avoucher_codes')->count())->toBe(0);

    DB::statement('DROP TRIGGER avoucher_abort');
    avoucherDeliver($this->app, avoucherCapture());

    // A new process derives the key from the stored row only.
    $fresh = new Elcreator\aVoucher\Codes\CodeVault(
        Elcreator\aVoucher\Codes\Keys::fromRaw((new Elcreator\aVoucher\Codes\KeyStore($this->app->make(Elcreator\aFina\Security\Crypt::class)))->master()),
        $this->app->make(Elcreator\aFina\Security\Crypt::class),
    );

    expect($fresh->hash(avoucherCodesOf()[0]))->toBe(DB::table('avoucher_codes')->value('code_hash'));
});

it('waits for full payment: a capture of a partly paid order issues nothing until the order is paid', function () {
    $shop = avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')], paymentStatus: 2));

    $partial = avoucherDeliver($this->app, avoucherCapture());
    $shop->orders['1001'] = avoucherOrder([avoucherLine('GIFT-25')]);
    $final = avoucherDeliver($this->app, avoucherCapture());

    expect($partial->kind)->toBe('succeeded')
        ->and($partial->receipt)->toBe(['skipped' => 'awaiting_full_payment'])
        ->and($final->receipt)->toBe(['issued' => 1, 'existing' => 0, 'mailed' => 1]);
});

it('issues when the order event reports the order paid, and only then', function () {
    $partly = avoucherOrder([avoucherLine('GIFT-25')], paymentStatus: 2);
    $shop = avoucherShop($this->app, $partly);

    $notPaid = avoucherDeliver($this->app, avoucherIngested($partly, true));
    $loads = $shop->loads;
    $shop->orders['1001'] = avoucherOrder([avoucherLine('GIFT-25')]);
    $paid = avoucherDeliver($this->app, avoucherIngested($shop->orders['1001']));
    $again = avoucherDeliver($this->app, avoucherIngested($shop->orders['1001']));

    expect($notPaid->receipt)->toBe(['skipped' => 'not_paid'])
        // The reported status decides without reading the shop.
        ->and($loads)->toBe(0)
        ->and($paid->receipt)->toBe(['issued' => 1, 'existing' => 0, 'mailed' => 1])
        ->and($again->receipt)->toBe(['issued' => 0, 'existing' => 1, 'mailed' => 0]);
});

it('trusts the shop over a stale order event and reads the paid statuses from config', function () {
    $stale = avoucherOrder([avoucherLine('GIFT-25')]);
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')], paymentStatus: 2));
    $outcome = avoucherDeliver($this->app, avoucherIngested($stale));

    $custom = avoucherBoot(['gift_cards.paid_statuses' => [7]]);
    avoucherShop($custom, avoucherOrder([avoucherLine('GIFT-25')], paymentStatus: 7));

    expect($outcome->receipt)->toBe(['skipped' => 'awaiting_full_payment'])
        ->and(avoucherDeliver($custom, avoucherCapture())->receipt['issued'])->toBe(1);
});

it('skips order events of another source or environment', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25')]));
    $order = avoucherOrder([avoucherLine('GIFT-25')]);
    $foreign = new Elcreator\aFina\Events\IntegrationEvent(Elcreator\aFina\Events\IntegrationEvent::newId(), 'OrderUpdated', 1, 'othershop', 'order', '1001', null,
        '2026-12-07T10:06:00.000Z', '2026-12-07T10:06:00.000Z', Elcreator\aFina\Events\IntegrationEvent::newId(), null, ['source' => 'othershop'] + $order->toArray());
    $test = avoucherIngested(avoucherOrder([avoucherLine('GIFT-25')], environment: 'test'));

    expect(avoucherDeliver($this->app, $foreign)->receipt)->toBe(['skipped' => 'other_source'])
        ->and(avoucherSubscriber($this->app)->handle(avoucherView($this->app, $test))->receipt)->toBe(['skipped' => 'other_environment'])
        ->and(DB::table('avoucher_gift_cards')->count())->toBe(0);
});

it('issues no new cards when gift cards are switched off', function () {
    $this->app['config']->set('cms.settings.aVoucher.gift_cards.enabled', false);
    $this->app->forgetInstance(Elcreator\aVoucher\GiftCards\GiftCardSettings::class);
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25', '2')]));

    $outcome = avoucherDeliver($this->app, avoucherCapture());

    expect($outcome->kind)->toBe('succeeded')
        ->and($outcome->receipt)->toBe(['skipped' => 'gift_cards_disabled'])
        ->and(DB::table('avoucher_gift_cards')->count())->toBe(0)
        ->and(avoucherMailer($this->app)->sent)->toBe([]);
});

it('still mails cards already issued when gift cards are switched off before the retry (order event too)', function () {
    avoucherShop($this->app, avoucherOrder([avoucherLine('GIFT-25', '1')]));
    avoucherMailer($this->app)->failures = 5;
    expect(avoucherCaught(fn () => avoucherDeliver($this->app, avoucherCapture())))->toBeInstanceOf(RetryableIntegrationException::class);
    expect(DB::table('avoucher_gift_cards')->whereNull('mailed_at')->count())->toBe(1);

    avoucherMailer($this->app)->failures = 0;
    $off = new Elcreator\aVoucher\GiftCards\GiftCardSubscriber(
        'live',
        Elcreator\aVoucher\GiftCards\GiftCardSettings::fromConfig(['gift_cards' => ['enabled' => false]]),
        $this->app->make(Elcreator\aVoucher\Orders\OrderSource::class),
        fn () => $this->app->make(Elcreator\aVoucher\GiftCards\GiftCardIssuer::class),
        fn () => $this->app->make(Elcreator\aVoucher\Delivery\GiftCardMailer::class),
    );

    $outcome = $off->handle(avoucherView($this->app, avoucherCapture()));

    expect($outcome->receipt)->toBe(['issued' => 0, 'existing' => 0, 'mailed' => 1])
        ->and(avoucherMailer($this->app)->sent)->toHaveCount(1)
        ->and(DB::table('avoucher_gift_cards')->count())->toBe(1);
});
