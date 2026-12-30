<?php

require_once __DIR__ . '/../Support/FakeModels.php';
require_once __DIR__ . '/../Support/SCommerceStubs.php';

use AvoucherTests\Fake\FakeOrder;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Internal\CaptureTreatment;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\SCommerce\OrderIngest;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\Payments\LedgerSubscriber;
use Elcreator\aFina\SCommerce\Payments\SCommerceLedger;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Elcreator\aVoucher\Accounting\LiabilityLedger;
use Elcreator\aVoucher\Accounting\Treatment;
use Elcreator\aVoucher\Accounting\Treatments;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Elcreator\aVoucher\Redemption\GiftCardRefunds;
use Elcreator\aVoucher\SCommerce\GiftCardBridge;
use Elcreator\aVoucher\SCommerce\GiftCardCheckout;
use Elcreator\aVoucher\SCommerce\GiftCardPaymentMethod;
use Elcreator\aVoucher\SCommerce\OrderRefunds;
use Elcreator\aVoucher\SCommerce\PaymentMethodInstaller;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Seiger\sCommerce\Payment\PaymentFlow;
use Seiger\sCommerce\Payment\PaymentSchedule;

beforeEach(function () {
    $this->app = avoucherBoot();
    $this->app->instance('events', new Dispatcher($this->app));
    PaymentFlow::$failIn = 0;

    Schema::create('s_orders', function (Blueprint $t) {
        $t->id();
        $t->string('identifier')->default('');
        $t->text('payment_info')->nullable();
        $t->text('products')->nullable();
        $t->text('user_info')->nullable();
        $t->decimal('cost', 12, 5)->default(0);
        $t->char('currency', 3)->default('EUR');
        $t->integer('payment_status')->default(0);
        $t->integer('status')->default(1);
        $t->text('meta')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('s_order_payments', function (Blueprint $t) {
        $t->id();
        $t->unsignedBigInteger('order_id');
        $t->unsignedInteger('sequence');
        $t->string('kind');
        $t->string('status');
        $t->decimal('amount', 12, 2);
        $t->char('currency', 3);
        $t->string('provider', 32);
        $t->string('provider_ref')->nullable();
        $t->string('parent_provider_ref')->nullable();
        $t->text('metadata')->nullable();
        $t->unique(['provider', 'provider_ref']);
    });
    Schema::create('s_payment_methods', function (Blueprint $t) {
        $t->id();
        $t->string('name');
        $t->string('class');
        $t->string('identifier')->default('');
        $t->boolean('active')->default(false);
        $t->integer('position')->default(0);
        $t->text('title')->nullable();
        $t->text('description')->nullable();
        $t->text('settings')->nullable();
        $t->timestamps();
    });

    GiftCardBridge::register($this->app, FakeOrder::class);
});

afterEach(function () {
    PaymentFlow::$failIn = 0;
});

function avoucherScOrder(int $costMinor = 4000, string $environment = 'live', string $currency = 'EUR', array $paymentInfo = []): FakeOrder
{
    $order = new FakeOrder();
    $order->identifier = 'ord-' . bin2hex(random_bytes(12));
    $order->cost = $costMinor / 100;
    $order->currency = $currency;
    $order->payment_info = $paymentInfo;
    $order->meta = ['integration' => ['environment' => $environment, 'actorId' => $environment === 'test' ? 7 : 0]];
    $order->save();

    return $order->fresh();
}

/** What sCommerce passes from processOrder(): the saved order as an array plus the checkout context. */
function avoucherCheckoutData(FakeOrder $order, array $extra = []): array
{
    return $order->fresh()->toArray() + ['checkout_context' => ['environment' => GiftCardCheckout::environment($order)]] + $extra;
}

function avoucherMethod(): GiftCardPaymentMethod
{
    return new GiftCardPaymentMethod('');
}

/** @return list<object> */
function avoucherLedger(FakeOrder $order): array
{
    return DB::table('s_order_payments')->where('order_id', $order->getKey())->orderBy('sequence')->get()->all();
}

it('pays an order in full from a gift card, without a gateway', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    $order = avoucherScOrder(4000);

    $result = avoucherMethod()->processPayment(avoucherCheckoutData($order));

    $ledger = avoucherLedger($order);
    expect($result['success'])->toBeTrue()
        ->and($result['giftcard'])->toBe(['redemptions' => [$hold->uuid], 'cards' => ['****-' . $hold->last4], 'paid' => '40.00', 'outstanding' => '0.00', 'currency' => 'EUR'])
        ->and($result)->not->toHaveKey('redirectTo')
        ->and($ledger)->toHaveCount(1)
        ->and($ledger[0]->provider)->toBe('giftcard-live')
        ->and($ledger[0]->provider_ref)->toBe($hold->uuid)
        ->and($ledger[0]->kind)->toBe('final')
        ->and($ledger[0]->status)->toBe('captured')
        ->and($ledger[0]->amount)->toEqual('40.00')
        ->and(json_decode($ledger[0]->metadata, true))->toBe(['environment' => 'live', 'card' => '****-' . $hold->last4, 'issuer' => 'shop', 'source' => 'avoucher',
            'afina_payment_id' => DB::table('afina_payments')->value('uuid'), 'afina_fact_id' => DB::table('afina_transactions')->value('fact_id'), 'method_code' => 'giftcard',
            'voucher_treatment' => 'unknown', 'liability_movement' => DB::table('avoucher_liability_movements')->where('kind', 'redemption')->value('uuid')])
        ->and($order->fresh()->payment_status)->toBe(3)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(1000)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0)
        ->and($_SESSION['aVoucher']['giftcards'])->toBe([])
        // payment_info and the ledger get ids, the last 4 and amounts: never the code.
        ->and(json_encode($result) . json_encode($ledger))->not->toContain(substr(str_replace('-', '', $card['code']), 0, 8));
});

it('pays part of an order and leaves exactly the rest for another method', function () {
    $this->app['config']->set('cms.settings.aVoucher.redeem.rest_url', 'https://shop.example.test/pay?order={order}');
    $this->app->forgetInstance(Elcreator\aVoucher\Redemption\RedeemSettings::class);
    $this->app->forgetInstance(GiftCardCheckout::class);
    $card = avoucherCard(2500);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherScOrder(4000);

    $result = avoucherMethod()->processPayment(avoucherCheckoutData($order));
    $order = $order->fresh();
    // What sCommerce asks the next method (the aFina pay link of K18) for: the unpaid rest.
    $rest = PaymentSchedule::nextPayment($order, (new PaymentFlow())->summary($order));

    expect($result['giftcard']['paid'])->toBe('25.00')
        ->and($result['giftcard']['outstanding'])->toBe('15.00')
        ->and($result['redirectTo'])->toBe('https://shop.example.test/pay?order=' . $order->identifier)
        ->and($order->payment_status)->toBe(2)
        ->and($rest['amountMinor'])->toBe(1500)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(0);
});

it('combines cards and frees a card the order did not need', function () {
    $a = avoucherCard(2500);
    $b = avoucherCard(2500);
    $c = avoucherCard(2500);
    foreach ([$a, $b, $c] as $card) {
        avoucherRedeemer()->apply($card['code']);
    }
    $order = avoucherScOrder(4000);

    $result = avoucherMethod()->processPayment(avoucherCheckoutData($order));

    expect($result['giftcard']['paid'])->toBe('40.00')
        ->and(array_map(fn ($row) => $row->amount, avoucherLedger($order)))->toEqual(['25.00', '15.00'])
        ->and(avoucherCardRow($b['id'])->balance_minor)->toBe(1000)
        ->and(avoucherCardRow($c['id'])->balance_minor)->toBe(2500)
        ->and(avoucherCardRow($c['id'])->held_minor)->toBe(0)
        ->and($order->fresh()->payment_status)->toBe(3);
});

it('never overpays an order when two checkouts pay it with different cards from the same request', function () {
    $a = avoucherCard(5000);
    $b = avoucherCard(5000);
    $order = avoucherScOrder(5000);
    // Both tabs got the same request for 50.00 before either paid.
    $request = PaymentSchedule::paymentRequest($order, PaymentSchedule::nextPayment($order, (new PaymentFlow())->summary($order)));

    avoucherRedeemer()->apply($a['code']);
    $first = avoucherMethod()->processPayment(['order' => $order->identifier, 'payment_request' => $request]);
    AvoucherVisitor::as('sess-b');
    avoucherRedeemer()->apply($b['code']);
    $second = avoucherMethod()->processPayment(['order' => $order->identifier, 'payment_request' => $request]);

    expect($first['giftcard']['paid'])->toBe('50.00')
        ->and($second)->toMatchArray(['success' => false, 'error_code' => GiftCardCheckout::NOTHING_DUE])
        ->and(array_map(fn ($row) => $row->amount, avoucherLedger($order)))->toEqual(['50.00'])
        ->and(DB::table('afina_payments')->count())->toBe(1)
        ->and((new PaymentFlow())->summary($order->fresh())->netMinor())->toBe(5000)
        ->and(avoucherCardRow($a['id'])->balance_minor)->toBe(0)
        // Card B was not needed: untouched and free again, and the session forgets it.
        ->and(avoucherCardRow($b['id'])->balance_minor)->toBe(5000)
        ->and(avoucherCardRow($b['id'])->held_minor)->toBe(0)
        ->and(DB::table('avoucher_redemptions')->where('code_id', $b['id'])->value('status'))->toBe('released')
        ->and($_SESSION['aVoucher']['giftcards'])->toBe([]);
});

it('debits only what the order still owes when another method paid after the request was made', function () {
    $card = avoucherCard(5000);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherScOrder(5000);
    $request = PaymentSchedule::paymentRequest($order, PaymentSchedule::nextPayment($order, (new PaymentFlow())->summary($order)));
    (new PaymentFlow())->record($order, new Seiger\sCommerce\Payment\LedgerEntry('final', 'captured', 30.0, 'EUR', 'mock-live', 'pi_late'));

    $result = avoucherMethod()->processPayment(['order' => $order->identifier, 'payment_request' => $request]);

    expect($result['giftcard']['paid'])->toBe('20.00')
        ->and($result['giftcard']['outstanding'])->toBe('0.00')
        ->and(array_map(fn ($row) => $row->amount, avoucherLedger($order)))->toEqual(['30.00', '20.00'])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(3000)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0)
        ->and($order->fresh()->payment_status)->toBe(3);
});

it('locks the order row before the card row in the debit transaction', function () {
    $card = avoucherCard(5000);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherScOrder(4000);
    $queries = [];
    // SQLite drops FOR UPDATE, so the order of the statements and their transaction level is what is checked.
    DB::listen(function ($query) use (&$queries) {
        $queries[] = [$query->sql, DB::transactionLevel()];
    });

    $result = avoucherMethod()->processPayment(['order' => $order->identifier]);

    $find = static function (string $needle, int $from = 0, int $to = PHP_INT_MAX) use ($queries): ?int {
        foreach ($queries as $i => [$sql]) {
            if ($i >= $from && $i < $to && str_contains($sql, $needle)) {
                return $i;
            }
        }

        return null;
    };
    $flip = $find('update "avoucher_redemptions" set "status"');
    $orderLock = $find('from "s_orders" where "s_orders"."id" = ?', 0, (int) $flip);
    $cardLock = $find('select * from "avoucher_gift_cards"', (int) $flip);

    expect($result['success'])->toBeTrue()
        ->and($flip)->not->toBeNull()
        ->and($orderLock)->not->toBeNull()
        ->and($cardLock)->toBeGreaterThan($flip)
        // One outer transaction holds the order lock; the card debit runs nested in it.
        ->and($queries[$orderLock][1])->toBe(1)
        ->and($queries[$flip][1])->toBe(2)
        ->and($queries[$cardLock][1])->toBe(2);
});

it('never pays a live order with a test card, nor a test order with a live card', function () {
    $test = avoucherCard(5000, 'test');
    avoucherRedeemer()->apply($test['code']);
    $live = avoucherScOrder(4000, 'live');

    $refused = avoucherMethod()->processPayment(avoucherCheckoutData($live));

    $liveCard = avoucherCard(5000, 'live');
    avoucherRedeemer()->apply($liveCard['code']);
    $testOrder = avoucherScOrder(4000, 'test');
    $refusedToo = avoucherMethod()->processPayment(avoucherCheckoutData($testOrder));

    expect(str_starts_with($test['code'], 'TEST-'))->toBeTrue()
        ->and($refused)->toMatchArray(['success' => false, 'error_code' => GiftCardRedeemer::INVALID])
        ->and($refusedToo)->toMatchArray(['success' => false, 'error_code' => GiftCardRedeemer::INVALID])
        ->and(DB::table('s_order_payments')->count())->toBe(0)
        ->and(avoucherCardRow($test['id'])->held_minor)->toBe(0)
        ->and(avoucherCardRow($liveCard['id'])->balance_minor)->toBe(5000);
});

it('pays a test order with a test card under the test ledger namespace', function () {
    $test = avoucherCard(5000, 'test');
    $hold = avoucherRedeemer()->apply($test['code'])->hold;
    $order = avoucherScOrder(4000, 'test');

    $result = avoucherMethod()->processPayment(avoucherCheckoutData($order));
    $ledger = avoucherLedger($order);

    expect($result['success'])->toBeTrue()
        ->and($ledger[0]->provider)->toBe('giftcard-test')
        ->and($ledger[0]->provider_ref)->toBe($hold->uuid)
        ->and(json_decode($ledger[0]->metadata, true)['environment'])->toBe('test');
});

it('refuses the method before sCommerce saves an order when no card is entered', function () {
    expect(avoucherMethod()->validatePayment(['payment' => ['method' => 'giftcard']]))->toBeFalse();

    avoucherRedeemer()->apply(avoucherCard()['code']);

    expect(avoucherMethod()->validatePayment(['payment' => ['method' => 'giftcard']]))->toBeTrue()
        ->and(avoucherMethod()->getIdentifier())->toBe('giftcard')
        ->and(avoucherMethod())->toBeInstanceOf(Seiger\sCommerce\Interfaces\InstallmentPaymentMethodInterface::class);
});

it('takes the code with a pay link and pays the rest of an order', function () {
    $card = avoucherCard(5000);
    $order = avoucherScOrder(4000);
    // Another method already received 10.00.
    (new PaymentFlow())->record($order, new Seiger\sCommerce\Payment\LedgerEntry('final', 'captured', 10.0, 'EUR', 'mock-live', 'pi_1'));
    $order = $order->fresh();
    // As payOrder(): the client sends the order identifier and the code; sCommerce adds the request.
    $request = PaymentSchedule::paymentRequest($order, PaymentSchedule::nextPayment($order, (new PaymentFlow())->summary($order)));

    $result = avoucherMethod()->processPayment(['order' => $order->identifier, 'giftcard_code' => $card['code'], 'payment_request' => $request]);

    expect($result['giftcard']['paid'])->toBe('30.00')
        ->and($order->fresh()->payment_status)->toBe(3)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(2000);
});

it('applies the brute-force limit to codes sent with a pay link', function () {
    $card = avoucherCard(5000);
    $order = avoucherScOrder(4000);

    $answers = [];
    for ($i = 0; $i < 6; $i++) {
        $answers[] = avoucherMethod()->processPayment(['order' => $order->identifier, 'giftcard_code' => 'ZZZZ-ZZZZ-ZZZZ-ZZZ' . ($i + 2)]);
    }
    $limited = avoucherMethod()->processPayment(['order' => $order->identifier, 'giftcard_code' => $card['code']]);

    expect(array_unique(array_column($answers, 'error_code')))->toBe([GiftCardRedeemer::INVALID])
        ->and($limited)->toBe($answers[0])
        ->and(DB::table('s_order_payments')->count())->toBe(0);
});

it('rolls the card debit back when the ledger refuses, and records the same reference on retry', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    $order = avoucherScOrder(4000);
    PaymentFlow::$failIn = 1;

    $failed = avoucherMethod()->processPayment(avoucherCheckoutData($order));

    expect($failed)->toMatchArray(['success' => false, 'error_code' => GiftCardCheckout::FAILED])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(DB::table('avoucher_redemptions')->where('uuid', $hold->uuid)->value('status'))->toBe('held')
        ->and(array_column(app(Journal::class)->forCode($card['id']), 'action'))->not->toContain('redeemed');

    // The customer pays again from the order's pay link: same hold, same ledger reference.
    $_SESSION['aVoucher']['giftcards'] = [$hold->uuid];
    $retry = avoucherMethod()->processPayment(['order' => $order->identifier]);

    expect($retry['success'])->toBeTrue()
        ->and(avoucherLedger($order)[0]->provider_ref)->toBe($hold->uuid)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(1000);
});

it('keeps a captured card when the next card fails, and says what was paid', function () {
    $a = avoucherCard(2500);
    $b = avoucherCard(2500);
    $holdA = avoucherRedeemer()->apply($a['code'])->hold;
    $holdB = avoucherRedeemer()->apply($b['code'])->hold;
    $order = avoucherScOrder(4000);
    PaymentFlow::$failIn = 2;

    $result = avoucherMethod()->processPayment(avoucherCheckoutData($order));

    expect($result['success'])->toBeTrue()
        ->and($result['giftcard']['redemptions'])->toBe([$holdA->uuid])
        ->and($result['giftcard']['paid'])->toBe('25.00')
        ->and($result['giftcard']['outstanding'])->toBe('15.00')
        ->and(avoucherLedger($order))->toHaveCount(1)
        ->and(avoucherCardRow($a['id'])->balance_minor)->toBe(0)
        ->and(avoucherCardRow($b['id'])->balance_minor)->toBe(2500)
        // The failed card stays held in the session, so the pay link can retry it.
        ->and($_SESSION['aVoucher']['giftcards'])->toBe([$holdB->uuid]);

    $retry = avoucherMethod()->processPayment(['order' => $order->identifier]);

    expect($retry['giftcard']['paid'])->toBe('15.00')
        ->and($order->fresh()->payment_status)->toBe(3)
        ->and(avoucherCardRow($b['id'])->balance_minor)->toBe(1000);
});

it('pays only the installment due at checkout of a payment schedule', function () {
    $card = avoucherCard(5000);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherScOrder(4000, 'live', 'EUR', ['schedule' => [
        ['id' => 'dep', 'kind' => 'deposit', 'amount' => 10, 'due' => 'checkout'],
        ['id' => 'fin', 'kind' => 'final', 'amount' => 30, 'due' => 'manual'],
    ]]);
    $request = PaymentSchedule::paymentRequest($order, (new PaymentFlow())->summary($order)->nextInstallment);

    $result = avoucherMethod()->processPayment(avoucherCheckoutData($order, ['payment_request' => $request]));

    expect($result['giftcard']['paid'])->toBe('10.00')
        ->and(avoucherLedger($order)[0]->kind)->toBe('deposit')
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(4000);
});

it('refuses an unknown order, a paid order, a forged request and a missing card without touching any card', function () {
    $card = avoucherCard(5000);
    $order = avoucherScOrder(4000);

    $noCard = avoucherMethod()->processPayment(avoucherCheckoutData($order));
    avoucherRedeemer()->apply($card['code']);
    $unknown = avoucherMethod()->processPayment(['order' => 'no-such-order']);
    $forged = avoucherMethod()->processPayment(['order' => $order->identifier, 'payment_request' => ['kind' => 'final', 'amount' => 1, 'currency' => 'USD', 'orderIdentifier' => $order->identifier]]);
    (new PaymentFlow())->record($order, new Seiger\sCommerce\Payment\LedgerEntry('final', 'captured', 40.0, 'EUR', 'mock-live', 'pi_2'));
    $paid = avoucherMethod()->processPayment(['order' => $order->identifier]);

    expect($noCard['error_code'])->toBe(GiftCardCheckout::REQUIRED)
        ->and($unknown['error_code'])->toBe(GiftCardCheckout::ORDER_NOT_FOUND)
        ->and($forged['error_code'])->toBe(GiftCardCheckout::REQUEST_INVALID)
        ->and($paid['error_code'])->toBe(GiftCardCheckout::NOTHING_DUE)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(5000);
});

it('leaves nothing in the ledger when a checkout is abandoned', function () {
    $card = avoucherCard(5000);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherScOrder(4000);

    Carbon\Carbon::setTestNow(Carbon\Carbon::now()->addHour());
    app(Elcreator\aVoucher\Redemption\GiftCardBalance::class)->sweep();
    Carbon\Carbon::setTestNow();

    expect(DB::table('s_order_payments')->count())->toBe(0)
        ->and(PaymentSchedule::nextPayment($order, (new PaymentFlow())->summary($order))['amountMinor'])->toBe(4000)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);
});

it('credits the card back with a refund row when the order is cancelled, once', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    $order = avoucherScOrder(4000);
    avoucherMethod()->processPayment(avoucherCheckoutData($order));

    $this->app->make('events')->dispatch('sCommerce.OrderCancelled', [['orderId' => $order->getKey(), 'previousStatus' => 1]]);
    $this->app->make('events')->dispatch('sCommerce.OrderCancelled', [['orderId' => $order->getKey(), 'previousStatus' => 1]]);

    $ledger = avoucherLedger($order);
    expect($ledger)->toHaveCount(2)
        ->and($ledger[1]->kind)->toBe('refund')
        ->and($ledger[1]->status)->toBe('refunded')
        ->and($ledger[1]->amount)->toEqual('40.00')
        ->and($ledger[1]->provider)->toBe('giftcard-live')
        ->and($ledger[1]->parent_provider_ref)->toBe($hold->uuid)
        ->and($ledger[1]->provider_ref)->toBe(DB::table('avoucher_credits')->value('uuid'))
        ->and($order->fresh()->payment_status)->toBe(6)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(DB::table('avoucher_credits')->value('actor'))->toBe(OrderRefunds::CANCEL_ACTOR);
});

it('refunds part of an order back onto the card through the extension point', function () {
    $card = avoucherCard(5000);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherScOrder(4000);
    avoucherMethod()->processPayment(avoucherCheckoutData($order));

    $credits = app(OrderRefunds::class)->refund($order->fresh(), 1000, 'rma-77', 'manager:3', 'returned item');

    expect($credits)->toHaveCount(1)
        ->and($credits[0]->amountMinor)->toBe(1000)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(2000)
        ->and($order->fresh()->payment_status)->toBe(7);
});

it('locks the order row before the redemption and the card when crediting back, as the debit does', function () {
    $first = avoucherCard(2000);
    $second = avoucherCard(5000);
    avoucherRedeemer()->apply($first['code']);
    avoucherRedeemer()->apply($second['code']);
    $order = avoucherScOrder(4000);
    avoucherMethod()->processPayment(avoucherCheckoutData($order));
    $queries = [];
    // SQLite drops FOR UPDATE, so the order of the statements and their transaction level is what is checked.
    DB::listen(function ($query) use (&$queries) {
        $queries[] = [$query->sql, DB::transactionLevel()];
    });

    $credits = app(OrderRefunds::class)->refund($order->fresh(), null, 'rma-78', 'manager:3');

    $all = static function (string $needle) use ($queries): array {
        return array_keys(array_filter($queries, static fn (array $q) => str_contains($q[0], $needle)));
    };
    $orderLock = $all('select * from "s_orders" where "s_orders"."id" = ?')[0] ?? null;
    $redemptionLocks = $all('select * from "avoucher_redemptions" where "uuid" = ?');
    $cardWrites = $all('update "avoucher_gift_cards"');
    $ledgerWrites = $all('insert into "s_order_payments"');

    expect($credits)->toHaveCount(2)
        ->and($orderLock)->not->toBeNull()
        ->and($queries[$orderLock][1])->toBe(1)
        ->and($redemptionLocks)->toHaveCount(2)
        ->and($cardWrites)->toHaveCount(2)
        ->and($ledgerWrites)->toHaveCount(2);

    // Per card: redemption, then card, then the ledger row, all nested in the transaction holding the order lock.
    foreach ([0, 1] as $i) {
        expect($redemptionLocks[$i])->toBeGreaterThan($orderLock)
            ->and($cardWrites[$i])->toBeGreaterThan($redemptionLocks[$i])
            ->and($ledgerWrites[$i])->toBeGreaterThan($cardWrites[$i])
            ->and($queries[$redemptionLocks[$i]][1])->toBeGreaterThan(1)
            ->and($queries[$cardWrites[$i]][1])->toBeGreaterThan(1);
    }
});

it('locks the cards of an order in ascending id before any redemption when crediting back, whatever the payment sequence', function (bool $newestFirst) {
    $first = avoucherCard(2000);
    $second = avoucherCard(5000);
    $sequence = $newestFirst ? [$second, $first] : [$first, $second];
    $order = avoucherScOrder($newestFirst ? 5500 : 4000);

    foreach ($sequence as $card) {
        avoucherRedeemer()->apply($card['code']);
    }

    avoucherMethod()->processPayment(avoucherCheckoutData($order));
    expect(DB::table('avoucher_redemptions')->where('status', 'captured')->orderBy('id')->pluck('code_id')->all())
        ->toBe(array_map(static fn (array $card) => $card['id'], $sequence));
    $queries = [];
    // SQLite drops FOR UPDATE, so the order of the statements is what is checked.
    DB::listen(function ($query) use (&$queries) {
        $queries[] = [$query->sql, $query->bindings, DB::transactionLevel()];
    });

    app(OrderRefunds::class)->refund($order->fresh(), null, 'rma-79', 'manager:3');

    $orderLock = null;
    $firstRedemptionLock = null;
    $cardsTouched = [];

    foreach ($queries as $i => [$sql, $bindings, $level]) {
        if ($orderLock === null && str_contains($sql, 'from "s_orders" where "s_orders"."id" = ?')) {
            $orderLock = $i;
        } elseif ($firstRedemptionLock === null && str_contains($sql, 'from "avoucher_redemptions" where "uuid" = ?')) {
            $firstRedemptionLock = $i;
        } elseif (str_contains($sql, '"avoucher_gift_cards"') && str_contains($sql, '"code_id" = ?')) {
            $cardsTouched[] = [$i, (int) end($bindings), $level];
        }
    }

    $ids = array_values(array_unique(array_column($cardsTouched, 1)));

    expect($orderLock)->not->toBeNull()
        ->and($firstRedemptionLock)->not->toBeNull()
        ->and($ids)->toBe([$first['id'], $second['id']])
        // Both cards are taken after the order and before the first redemption, inside the refund transaction.
        ->and($cardsTouched[0][0])->toBeGreaterThan($orderLock)
        ->and($cardsTouched[1][0])->toBeLessThan($firstRedemptionLock)
        ->and($cardsTouched[0][2])->toBeGreaterThan(1)
        ->and(avoucherCardRow($first['id'])->balance_minor)->toBe(2000)
        ->and(avoucherCardRow($second['id'])->balance_minor)->toBe(5000);
})->with(['paid oldest card first' => false, 'paid newest card first' => true]);

it('does not credit back on cancel when switched off', function () {
    $this->app['config']->set('cms.settings.aVoucher.redeem.credit_on_cancel', false);
    $this->app->forgetInstance(Elcreator\aVoucher\Redemption\RedeemSettings::class);
    $this->app->forgetInstance(OrderRefunds::class);
    $card = avoucherCard(5000);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherScOrder(4000);
    avoucherMethod()->processPayment(avoucherCheckoutData($order));

    $this->app->make('events')->dispatch('sCommerce.OrderCancelled', [['orderId' => $order->getKey()]]);

    expect(avoucherCardRow($card['id'])->balance_minor)->toBe(1000)
        ->and(avoucherLedger($order))->toHaveCount(1);
});

it('installs the payment method row once and renders a pay form without any code', function () {
    $installer = app(PaymentMethodInstaller::class);

    $first = $installer->install();
    $again = $installer->install(['active' => false]);
    $order = avoucherScOrder(4000);
    $form = avoucherMethod()->payButton($order->identifier);

    expect($first)->toMatchArray(['created' => true, 'key' => 'giftcard', 'active' => true])
        ->and($again)->toMatchArray(['created' => false, 'id' => $first['id'], 'active' => true])
        ->and(DB::table('s_payment_methods')->where('name', 'giftcard')->value('class'))->toBe(GiftCardPaymentMethod::class)
        ->and($form)->toContain('name="giftcard_code"')->toContain('value="' . $order->identifier . '"')->toContain('40.00 EUR')
        ->and(avoucherMethod()->payButton('no-such-order'))->toBe('');
});

it('registers once per container and listens for cancelled orders', function () {
    $before = app(GiftCardCheckout::class);
    GiftCardBridge::register($this->app, FakeOrder::class);

    expect(app(GiftCardCheckout::class))->toBe($before)
        ->and($this->app->make('events')->hasListeners('sCommerce.OrderCancelled'))->toBeTrue()
        ->and($this->app->bound(GiftCardRedeemer::CART_CURRENCY))->toBeTrue()
        // The keys aFina's ledger consumer writes (SCommerceLedger::provider), so it adds no second row.
        ->and(GiftCardCheckout::provider('live'))->toBe('giftcard-live')
        ->and(GiftCardCheckout::provider('test'))->toBe('giftcard-test');
});

/** Finance rows of the order's payments and their events, by table. */
function avoucherFinanceCounts(): array
{
    return array_map(static fn (string $table) => DB::table($table)->count(), [
        'payments' => 'afina_payments', 'transactions' => 'afina_transactions', 'events' => 'afina_events', 'deliveries' => 'afina_deliveries']);
}

/**
 * The real aFina sCommerce adapter over the test orders, as the order source of the issuing consumers.
 * OrderProviderInterface is bound to it as SCommerceBootstrap binds it; the bootstrap itself would also
 * attach its order observers and listeners, which publish order events of their own.
 */
function avoucherAdapter(): SCommerceAdapter
{
    $app = Container::getInstance();
    $adapter = new SCommerceAdapter(FakeOrder::class, new OrderMapper(), new OrderIngest(app(EventPublisher::class)));
    $app->instance(SCommerceAdapter::class, $adapter);
    $app->bindIf(OrderProviderInterface::class, static fn ($app) => $app->make(SCommerceAdapter::class));

    return $adapter;
}

/** An order selling one 25 EUR gift card, plus a shipped mug when `mugMinor` is positive. */
function avoucherGiftOrder(int $mugMinor = 0): FakeOrder
{
    $order = avoucherScOrder(2500 + $mugMinor);
    $order->products = array_values(array_filter([
        ['product_id' => 10, 'sku' => 'GIFT-25', 'quantity' => 1, 'price' => 25, 'sumAsFloat' => 25, 'requires_shipping' => false, 'tracks_inventory' => false],
        $mugMinor > 0 ? ['product_id' => 11, 'sku' => 'MUG-1', 'quantity' => 1, 'price' => $mugMinor / 100, 'sumAsFloat' => $mugMinor / 100, 'requires_shipping' => true] : null,
    ]));
    $order->user_info = ['email' => 'buyer@example.test'];
    $order->save();

    return $order->fresh();
}

/** The stored PaymentCaptured events, oldest first. */
function avoucherStoredCaptures(): array
{
    return array_values(array_filter(array_map(static fn ($record) => $record->event, (new EventStore())->after(0)),
        static fn ($event) => $event->event_type === 'PaymentCaptured'));
}

/** A gateway capture of the rest of an order, as Finance publishes it for an aFina payment method. */
function avoucherGatewayCapture(FakeOrder $order, int $minor): IntegrationEvent
{
    $payment = (object) ['uuid' => '0192a4f0-7c1e-7d3a-9b1e-4f5c2a1d4e01', 'order_local_id' => (string) $order->getKey(), 'commerce_source' => 'scommerce',
        'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99', 'provider' => 'mock', 'account_key' => 'acct_demo', 'ledger_kind' => 'final'];
    $transaction = (object) ['fact_id' => '0192a4f0-7c1e-7d3a-9b1e-4f5c2a1d4e02', 'uuid' => '0192a4f0-7c1e-7d3a-9b1e-4f5c2a1d4e03',
        'provider_fact_id' => 'pi_rest', 'amount_minor' => $minor, 'currency' => 'EUR', 'method_code' => 'card'];
    $context = new ExecutionContext('live', $payment->connection_id, 'acct_demo', '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', null);

    return PaymentCaptured::event($payment, $transaction, $context, IntegrationEvent::newId(), '2026-12-07T10:05:00.000Z', '2026-12-07T10:05:00.100Z');
}

/** aFina's sCommerce ledger consumer (K18) handling an event the way `afina:deliver` gives it. */
function avoucherLedgerConsumer(IntegrationEvent $event): Elcreator\aFina\Delivery\DeliveryOutcome
{
    LedgerSubscriber::installPolicy(app('config'));
    $consumer = new LedgerSubscriber(avoucherAdapter(), new SCommerceLedger());

    return $consumer->handle(avoucherView(Container::getInstance(), $event, LedgerSubscriber::ID));
}

it('records a card payment as one Finance capture whose PaymentCaptured issues the cards bought', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    $order = avoucherGiftOrder();
    avoucherAdapter();

    avoucherMethod()->processPayment(avoucherCheckoutData($order));
    $events = avoucherStoredCaptures();
    $payment = DB::table('afina_payments')->first();
    $p = $events[0]->payload;

    expect($events)->toHaveCount(1)
        ->and(avoucherFinanceCounts())->toMatchArray(['payments' => 1, 'transactions' => 1, 'events' => 1])
        ->and($payment->provider)->toBe('giftcard')
        ->and($payment->remote_payment_id)->toBe($hold->uuid)
        ->and($payment->connection_id)->toBe('')
        ->and($p['provider'])->toBe('giftcard')
        ->and($p['provider_ref'])->toBe($hold->uuid)
        ->and($p['method_code'])->toBe('giftcard')
        ->and($p['ledger_kind'])->toBe('final')
        ->and($p['environment'])->toBe('live')
        ->and($p['amount_minor'])->toBe(2500)
        ->and($p['allocations'])->toHaveCount(1)
        ->and($p['allocations'][0])->toMatchArray(['commerce_source' => 'scommerce', 'order_local_id' => (string) $order->getKey(), 'amount_minor' => 2500])
        // Fanned out to the live issuing consumer in the same transaction.
        ->and(DB::table('afina_deliveries')->where('consumer_id', AVOUCHER_LIVE)->count())->toBe(1)
        // Never the code in the fact, its event or its delivery.
        ->and(avoucherDatabaseDump())->not->toContain($card['code']);

    $outcome = avoucherDeliver($this->app, $events[0]);

    expect($outcome->receipt)->toBe(['issued' => 1, 'existing' => 0, 'mailed' => 1])
        ->and(DB::table('avoucher_gift_cards')->where('order_local_id', (string) $order->getKey())->pluck('amount_minor')->all())->toBe([2500]);
});

it('leaves one ledger row per card debit: the K18 ledger consumer finds the row and adds none', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    $order = avoucherScOrder(4000);
    avoucherMethod()->processPayment(avoucherCheckoutData($order));

    $outcome = avoucherLedgerConsumer(avoucherStoredCaptures()[0]);
    $ledger = avoucherLedger($order);

    expect($outcome->kind)->toBe('succeeded')
        ->and($outcome->receipt)->toBe(['ledger' => [['order' => (string) $order->getKey(), 'created' => false]]])
        ->and($ledger)->toHaveCount(1)
        ->and($ledger[0]->provider)->toBe('giftcard-live')
        ->and($ledger[0]->provider_ref)->toBe($hold->uuid)
        ->and((new PaymentFlow())->summary($order->fresh())->capturedMinor)->toBe(4000)
        ->and($order->fresh()->payment_status)->toBe(3);
});

/** A card of the issuer `shop` classified as a manager would, or left unknown. */
function avoucherTreatedCard(int $minor, string $treatment): array
{
    $card = avoucherCard($minor);

    if ($treatment !== Treatment::UNKNOWN) {
        app(Treatments::class)->classify($card['id'], $treatment, '2026-01-01', 'shop', 'Accountant approved', 'mgr:1');
    }

    return $card;
}

it('sends the treatment of a card that pays part of an order with its Finance capture', function (string $treatment, string $role) {
    avoucherRedeemer()->apply(avoucherTreatedCard(1000, $treatment)['code']);
    $order = avoucherScOrder(4000);

    $result = avoucherMethod()->processPayment(avoucherCheckoutData($order));
    $payload = avoucherStoredCaptures()[0]->payload;
    $sent = class_exists(CaptureTreatment::class) ? ['treatment' => ['role' => $role, 'voucher_treatment' => $treatment,
        'movement_ref' => DB::table('avoucher_liability_movements')->where('kind', 'redemption')->value('uuid')]] : [];

    // Whatever the treatment, the card's money counts as captured money of the order.
    expect($result['giftcard'])->toMatchArray(['paid' => '10.00', 'outstanding' => '30.00'])
        ->and($payload)->toMatchArray(['amount_minor' => 1000, 'method_code' => 'giftcard', 'ledger_kind' => 'final'])
        // An aFina before 0.1.85 gets the capture of before, without the member.
        ->and(array_intersect_key($payload, ['treatment' => true]))->toEqual($sent)
        ->and(avoucherLedger($order))->toHaveCount(1);
})->with([
    'single-purpose' => [Treatment::SINGLE_PURPOSE, 'payment'],
    'multi-purpose' => [Treatment::MULTI_PURPOSE, 'payment'],
    'customer credit' => [Treatment::CUSTOMER_CREDIT, 'payment'],
    'promotional' => [Treatment::PROMOTIONAL, 'discount'],
    'unknown' => [Treatment::UNKNOWN, 'review'],
]);

it('leaves a capture as it was when its card is classified later, and sends the decision with the next one', function () {
    $card = avoucherTreatedCard(5000, Treatment::UNKNOWN);
    avoucherRedeemer()->apply($card['code']);
    avoucherMethod()->processPayment(avoucherCheckoutData(avoucherScOrder(1000)));
    $before = DB::table('afina_events')->get()->all();

    $classification = app(Treatments::class)->classify($card['id'], Treatment::MULTI_PURPOSE, '2026-01-01', 'shop', 'Accountant approved', 'mgr:1');
    app(LiabilityLedger::class)->classified($card['id'], $classification, 'mgr:1');
    $after = DB::table('afina_events')->get()->all();

    avoucherRedeemer()->apply($card['code']);
    avoucherMethod()->processPayment(avoucherCheckoutData(avoucherScOrder(1000)));
    [$first, $second] = array_map(static fn ($event) => $event->payload['treatment'], avoucherStoredCaptures());
    // How a consumer resolves the first capture: the movement it names, read again after the classification.
    $movement = array_values(array_filter(app(LiabilityLedger::class)->forCard($card['id']), static fn (array $m) => $m['id'] === $first['movement_ref']))[0];

    expect($after)->toEqual($before)
        ->and($first)->toMatchArray(['role' => 'review', 'voucher_treatment' => 'unknown'])
        ->and($second)->toMatchArray(['role' => 'payment', 'voucher_treatment' => 'multi_purpose'])
        ->and($movement)->toMatchArray(['kind' => 'redemption', 'treatment' => 'multi_purpose', 'role' => 'payment', 'classified_later' => true]);
})->skip(!class_exists(CaptureTreatment::class), 'needs aFina 0.1.85');

it('rolls back the debit, the Finance capture and its event together when the ledger refuses', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    $order = avoucherScOrder(4000);
    PaymentFlow::$failIn = 1;

    $failed = avoucherMethod()->processPayment(avoucherCheckoutData($order));

    expect($failed['error_code'])->toBe(GiftCardCheckout::FAILED)
        ->and(avoucherFinanceCounts())->toBe(['payments' => 0, 'transactions' => 0, 'events' => 0, 'deliveries' => 0])
        ->and(avoucherLedger($order))->toBe([])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(DB::table('avoucher_redemptions')->where('uuid', $hold->uuid)->value('status'))->toBe('held');

    $_SESSION['aVoucher']['giftcards'] = [$hold->uuid];
    avoucherMethod()->processPayment(['order' => $order->identifier]);

    expect(avoucherFinanceCounts())->toMatchArray(['payments' => 1, 'transactions' => 1, 'events' => 1])
        ->and(avoucherLedger($order))->toHaveCount(1);
});

it('writes no ledger row and debits nothing when Finance refuses the capture', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    $order = avoucherScOrder(4000);
    // A registry without the giftcard source: InternalPayments refuses the capture.
    $this->app->instance(Elcreator\aFina\Finance\ProviderRegistry::class, new Elcreator\aFina\Finance\ProviderRegistry());
    $this->app->forgetInstance(Elcreator\aFina\Finance\Internal\InternalPayments::class);
    $this->app->forgetInstance(GiftCardCheckout::class);

    $failed = avoucherMethod()->processPayment(avoucherCheckoutData($order));

    expect($failed['error_code'])->toBe(GiftCardCheckout::FAILED)
        ->and(avoucherFinanceCounts())->toBe(['payments' => 0, 'transactions' => 0, 'events' => 0, 'deliveries' => 0])
        ->and(avoucherLedger($order))->toBe([])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(DB::table('avoucher_redemptions')->where('uuid', $hold->uuid)->value('status'))->toBe('held');
});

it('issues the cards of a partly card-paid order only once the rest is paid, whichever consumer runs first', function () {
    $card = avoucherCard(2500);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherGiftOrder(1500);
    $adapter = avoucherAdapter();

    avoucherMethod()->processPayment(avoucherCheckoutData($order));
    $cardPaid = avoucherDeliver($this->app, avoucherStoredCaptures()[0]);

    // The snapshot comes from the order row, whose status the ledger projected: partly paid.
    expect($adapter->get((string) $order->getKey())->paymentStatus)->toBe(2)
        ->and($cardPaid->receipt)->toBe(['skipped' => 'awaiting_full_payment'])
        ->and(DB::table('avoucher_gift_cards')->where('order_local_id', (string) $order->getKey())->count())->toBe(0);

    // The gateway pays the rest; aVoucher sees the capture before the ledger consumer recorded it.
    $rest = avoucherGatewayCapture($order, 1500);
    $early = avoucherDeliver($this->app, $rest);
    avoucherLedgerConsumer($rest);
    $paid = $adapter->get((string) $order->getKey());
    // sCommerce reports the new payment status; aFina's OrderIngest publishes OrderUpdated.
    $updated = avoucherDeliver($this->app, avoucherIngested($paid));
    $again = avoucherDeliver($this->app, $rest);

    expect($early->receipt)->toBe(['skipped' => 'awaiting_full_payment'])
        ->and($paid->paymentStatus)->toBe(3)
        ->and($updated->receipt)->toBe(['issued' => 1, 'existing' => 0, 'mailed' => 1])
        ->and($again->receipt)->toBe(['issued' => 0, 'existing' => 1, 'mailed' => 0])
        ->and(DB::table('avoucher_gift_cards')->where('order_local_id', (string) $order->getKey())->pluck('amount_minor')->all())->toBe([2500]);
});

it('issues on the top-up capture when the ledger consumer recorded it first', function () {
    $card = avoucherCard(2500);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherGiftOrder(1500);
    avoucherAdapter();
    avoucherMethod()->processPayment(avoucherCheckoutData($order));

    $rest = avoucherGatewayCapture($order, 1500);
    avoucherLedgerConsumer($rest);

    expect(avoucherDeliver($this->app, $rest)->receipt)->toBe(['issued' => 1, 'existing' => 0, 'mailed' => 1]);
});

it('refunds a payment recorded before 0.4.0 under the legacy giftcard key', function () {
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    $order = avoucherScOrder(4000);
    avoucherMethod()->processPayment(avoucherCheckoutData($order));
    // As V02 wrote live payments.
    DB::table('s_order_payments')->where('provider_ref', $hold->uuid)->update(['provider' => 'giftcard']);

    $this->app->make('events')->dispatch('sCommerce.OrderCancelled', [['orderId' => $order->getKey()]]);
    $ledger = avoucherLedger($order);

    expect($ledger)->toHaveCount(2)
        ->and($ledger[1]->provider)->toBe('giftcard')
        ->and($ledger[1]->parent_provider_ref)->toBe($hold->uuid)
        ->and($order->fresh()->payment_status)->toBe(6)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(GiftCardCheckout::paymentProvider($hold->uuid, 'live'))->toBe('giftcard')
        ->and(GiftCardCheckout::paymentProvider('0192a4f0-7c1e-7d3a-9b1e-000000000000', 'live'))->toBe('giftcard-live');
});

/** The refunds of internal payments aFina Finance holds, oldest first, and the PaymentRefunded events. */
function avoucherFinanceRefunds(): array
{
    return [DB::table('afina_refunds')->orderBy('id')->get()->all(), array_values(array_filter(
        array_map(static fn ($record) => $record->event, (new EventStore())->after(0)), static fn ($event) => $event->event_type === 'PaymentRefunded'))];
}

/** An order of 40 EUR paid by a new card of 50 EUR. */
function avoucherPaidByCard(): array
{
    $card = avoucherCard(5000);
    $hold = avoucherRedeemer()->apply($card['code'])->hold;
    $order = avoucherScOrder(4000);
    avoucherMethod()->processPayment(avoucherCheckoutData($order));

    return [$order->fresh(), $card, $hold->uuid];
}

it('records money put back onto a card as one Finance refund, also when the call is repeated', function () {
    [$order, $card, $redemption] = avoucherPaidByCard();
    $reason = 'Jana Nova returned the shoes';

    $credit = app(OrderRefunds::class)->refund($order, 1000, 'rma-1', 'mgr:' . str_repeat('é', 60), $reason)[0];
    $again = app(OrderRefunds::class)->refund($order, 1000, 'rma-1', 'mgr:3', $reason)[0];
    [$refunds, $events] = avoucherFinanceRefunds();
    $payment = DB::table('afina_payments')->first();

    expect($again->uuid)->toBe($credit->uuid)
        ->and($again->replayed)->toBeTrue()
        ->and($refunds)->toHaveCount(1)
        ->and($refunds[0]->status)->toBe('confirmed')
        ->and($refunds[0]->provider_refund_id)->toBe($credit->uuid)
        ->and((int) $refunds[0]->amount_minor)->toBe(1000)
        ->and($refunds[0]->reason)->toBe('gift_card_credit')
        ->and(json_encode($events[0]->payload))->not->toContain('Jana')
        ->and(DB::table('avoucher_credits')->value('reason'))->toBe($reason)
        ->and((int) $payment->refunded_minor)->toBe(1000)
        ->and($events)->toHaveCount(1)
        ->and($events[0]->payload)->toMatchArray(['provider' => 'giftcard', 'provider_ref' => $credit->uuid, 'parent_provider_ref' => $redemption, 'amount_minor' => 1000, 'currency' => 'EUR'])
        ->and(json_decode(avoucherLedger($order)[1]->metadata, true))->toMatchArray(['afina_payment_id' => $payment->uuid, 'afina_refund_id' => $refunds[0]->uuid])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(2000)
        ->and(avoucherDatabaseDump())->not->toContain($card['code']);

    // The rest goes back on cancel, twice reported: a second refund of the same payment, for the rest only.
    $this->app->make('events')->dispatch('sCommerce.OrderCancelled', [['orderId' => $order->getKey()]]);
    $this->app->make('events')->dispatch('sCommerce.OrderCancelled', [['orderId' => $order->getKey()]]);

    expect(array_map(static fn ($refund) => (int) $refund->amount_minor, avoucherFinanceRefunds()[0]))->toBe([1000, 3000])
        ->and((int) DB::table('afina_payments')->value('refunded_minor'))->toBe(4000)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000);
});

it('leaves one refund row in the ledger: aFina\'s ledger consumer finds the row of the credit and adds none', function () {
    [$order] = avoucherPaidByCard();
    app(OrderRefunds::class)->refund($order, 1500, 'rma-2', 'mgr:3');

    $outcome = avoucherLedgerConsumer(avoucherFinanceRefunds()[1][0]);

    expect($outcome->receipt)->toBe(['ledger' => [['order' => (string) $order->getKey(), 'created' => false]]])
        ->and(avoucherLedger($order))->toHaveCount(2)
        ->and((new PaymentFlow())->summary($order->fresh())->refundedMinor)->toBe(1500);
});

it('records a credit of one payment without a shop row in Finance too, whose consumer then writes the shop row once', function () {
    [$order, $card, $redemption] = avoucherPaidByCard();

    $credit = app(GiftCardRefunds::class)->creditBack($redemption, 1200, 'by-hand', 'mgr:3');
    $event = avoucherFinanceRefunds()[1][0];
    $outcomes = [avoucherLedgerConsumer($event), avoucherLedgerConsumer($event)];

    expect(array_map(static fn ($outcome) => $outcome->receipt['ledger'][0]['created'], $outcomes))->toBe([true, false])
        ->and(avoucherLedger($order)[1])->toMatchObject(['kind' => 'refund', 'provider_ref' => $credit->uuid, 'parent_provider_ref' => $redemption])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(2200);
});

it('credits and records once when two calls with one reference run at the same moment', function () {
    [$order, $card, $redemption] = avoucherPaidByCard();
    $other = null;
    // The other call commits after this one looked its reference up and before it takes the redemption.
    DB::listen(function ($query) use (&$other, $redemption): void {
        if ($other === null && str_contains($query->sql, 'from "avoucher_credits"')) {
            $other = false;
            $other = app(GiftCardRefunds::class)->creditBack($redemption, 1000, 'twice', 'mgr:4');
        }
    });

    $credit = app(GiftCardRefunds::class)->creditBack($redemption, 1000, 'twice', 'mgr:3');

    expect($credit->uuid)->toBe($other->uuid)
        ->and($credit->replayed)->toBeTrue()
        ->and(avoucherFinanceRefunds()[0])->toHaveCount(1)
        ->and(avoucherFinanceRefunds()[1])->toHaveCount(1)
        ->and((int) DB::table('afina_payments')->value('refunded_minor'))->toBe(1000)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(2000);
});

it('undoes the credit and its Finance refund together when the ledger or Finance refuses, and a repeat records both', function (string $refuses) {
    [$order, $card] = avoucherPaidByCard();
    $registry = $this->app->make(Elcreator\aFina\Finance\ProviderRegistry::class);

    if ($refuses === 'ledger') {
        PaymentFlow::$failIn = 1;
    } else {
        // A registry without the giftcard source: InternalPayments refuses the refund.
        $this->app->instance(Elcreator\aFina\Finance\Internal\InternalPayments::class,
            new Elcreator\aFina\Finance\Internal\InternalPayments(new Elcreator\aFina\Finance\ProviderRegistry(), $this->app->make(EventPublisher::class)));
    }

    $this->app->make('events')->dispatch('sCommerce.OrderCancelled', [['orderId' => $order->getKey()]]);

    expect(avoucherFinanceRefunds())->toBe([[], []])
        ->and((int) DB::table('afina_payments')->value('refunded_minor'))->toBe(0)
        ->and(DB::table('avoucher_credits')->count())->toBe(0)
        ->and((int) DB::table('avoucher_redemptions')->value('refunded_minor'))->toBe(0)
        ->and(DB::table('avoucher_liability_movements')->where('kind', 'restoration')->count())->toBe(0)
        ->and(avoucherLedger($order))->toHaveCount(1)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(1000);

    $this->app->instance(Elcreator\aFina\Finance\Internal\InternalPayments::class,
        new Elcreator\aFina\Finance\Internal\InternalPayments($registry, $this->app->make(EventPublisher::class)));
    $this->app->make('events')->dispatch('sCommerce.OrderCancelled', [['orderId' => $order->getKey()]]);

    expect(avoucherFinanceRefunds()[0])->toHaveCount(1)
        ->and(avoucherLedger($order))->toHaveCount(2)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000);
})->with(['ledger', 'Finance']);

it('credits nothing when another refund of the payment in Finance leaves less than the credit', function () {
    [$order, $card, $redemption] = avoucherPaidByCard();
    DB::transaction(fn () => app(Elcreator\aFina\Finance\Internal\InternalPayments::class)->refund(new Elcreator\aFina\Finance\Internal\InternalRefund(
        source: 'giftcard', reference: 'site-own', captureReference: $redemption, money: new Elcreator\aFina\Events\Money(3000, 'EUR'))));

    expect(fn () => app(OrderRefunds::class)->refund($order, 2000, 'rma-3', 'mgr:3'))->toThrow(Elcreator\aFina\Finance\Internal\InternalRefundExceedsCapture::class)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(1000)
        ->and(app(OrderRefunds::class)->refund($order, 1000, 'rma-4', 'mgr:3'))->toHaveCount(1);
});

it('records only the later credit when an earlier one of the payment was made before the update', function () {
    [$order, $card] = avoucherPaidByCard();
    // As before the update: the card and the shop are credited, Finance is not told.
    $this->app->instance(Elcreator\aVoucher\Redemption\GiftCardBalance::class,
        new Elcreator\aVoucher\Redemption\GiftCardBalance(app(Journal::class), app(LiabilityLedger::class)));
    $this->app->forgetInstance(GiftCardRefunds::class);
    $this->app->forgetInstance(OrderRefunds::class);
    app(OrderRefunds::class)->refund($order, 1000, 'old', 'mgr:3');
    $before = avoucherFinanceRefunds()[0];

    foreach ([Elcreator\aVoucher\Redemption\GiftCardBalance::class, GiftCardRefunds::class, OrderRefunds::class] as $class) {
        $this->app->forgetInstance($class);
    }

    (new Elcreator\aVoucher\aVoucherServiceProvider($this->app))->register();
    $refunds = new OrderRefunds(FakeOrder::class, app(GiftCardRefunds::class), app(Elcreator\aVoucher\Redemption\RedeemSettings::class), new Psr\Log\NullLogger());
    $refunds->refund($order, 1000, 'old', 'mgr:3');
    $refunds->refund($order, null, 'new', 'mgr:3');

    expect($before)->toBe([])
        ->and(array_map(static fn ($refund) => (int) $refund->amount_minor, avoucherFinanceRefunds()[0]))->toBe([3000])
        ->and((new PaymentFlow())->summary($order->fresh())->refundedMinor)->toBe(4000)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000);
});

it('credits a payment Finance does not know as before, among the other payments of its order', function () {
    [$order, $card, $redemption] = avoucherPaidByCard();
    DB::table('afina_payments')->where('remote_payment_id', $redemption)->update(['remote_payment_id' => 'another-redemption']);

    $credits = app(OrderRefunds::class)->refund($order, null, 'rma-5', 'mgr:3');

    expect($credits[0]->financeRefundId)->toBeNull()
        ->and(avoucherFinanceRefunds())->toBe([[], []])
        ->and(json_decode(avoucherLedger($order)[1]->metadata, true))->toBe(['environment' => 'live', 'source' => 'avoucher'])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000);
});

it('credits as before without aFina Finance', function () {
    [$order, $card, $redemption] = avoucherPaidByCard();
    $this->app->offsetUnset(Elcreator\aFina\Finance\Internal\InternalPayments::class);

    expect(Elcreator\aVoucher\Redemption\FinanceRefunds::find($this->app))->toBeNull()
        ->and(app(GiftCardRefunds::class)->creditBack($redemption, null, 'rma-6', 'mgr:3')?->amountMinor)->toBe(4000)
        ->and(avoucherFinanceRefunds())->toBe([[], []])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000);
});

it('pays with a card of an earlier issuer as before and keeps that issuer', function () {
    $card = avoucherCard(5000);
    $this->app['config']->set('cms.settings.aVoucher.issuer', 'acme');
    $this->app->forgetInstance(Elcreator\aVoucher\GiftCards\GiftCardSettings::class);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherScOrder(4000);

    expect(avoucherMethod()->processPayment(avoucherCheckoutData($order))['success'])->toBeTrue()
        ->and(json_decode(avoucherLedger($order)[0]->metadata, true)['issuer'])->toBe('shop')
        ->and(DB::table('avoucher_liability_movements')->pluck('entity')->unique()->all())->toBe(['shop'])
        ->and(DB::table('avoucher_codes')->value('issuer'))->toBe('shop');
});

/** Switches the gift card payment off the way an operator does: the setting or the inactive method row. */
function avoucherSwitchOff(Container $app, string $how): void
{
    if ($how === 'setting') {
        $app['config']->set('cms.settings.aVoucher.redeem.enabled', false);
        $app->forgetInstance(Elcreator\aVoucher\Redemption\RedeemSettings::class);
        $app->forgetInstance(GiftCardRedeemer::class);
        $app->forgetInstance(GiftCardCheckout::class);
        $app->forgetInstance(OrderRefunds::class);

        return;
    }

    $app->make(PaymentMethodInstaller::class)->install(['active' => false]);
}

it('refuses code entry, shows no widget and offers no pay form when the method is off', function (string $how) {
    $card = avoucherCard(5000);
    $order = avoucherScOrder(4000);
    avoucherSwitchOff($this->app, $how);

    $apply = app(Elcreator\aVoucher\Storefront\GiftCardController::class)->apply(Illuminate\Http\Request::create('https://shop.example.test/avoucher/giftcard', 'POST', ['giftcard_code' => $card['code']], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $unknown = app(Elcreator\aVoucher\Storefront\GiftCardController::class)->apply(Illuminate\Http\Request::create('https://shop.example.test/avoucher/giftcard', 'POST', ['giftcard_code' => 'ZZZZ-ZZZZ-ZZZZ-ZZZZ'], [], [], ['HTTP_ACCEPT' => 'application/json']));

    expect($apply->getStatusCode())->toBe(422)
        ->and($apply->getContent())->toBe($unknown->getContent())
        ->and(DB::table('avoucher_redemptions')->count())->toBe(0)
        ->and(app(Elcreator\aVoucher\Storefront\GiftCardSnippet::class)())->toBe('')
        ->and(avoucherMethod()->payButton($order->identifier))->toBe('')
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);
})->with(['setting' => 'setting', 'inactive method row' => 'row']);

it('reports the method inactive when redemption is off and deactivates the row on request', function () {
    app(PaymentMethodInstaller::class)->install();
    expect(avoucherMethod()->isActive())->toBeTrue();

    avoucherSwitchOff($this->app, 'setting');
    expect(avoucherMethod()->isActive())->toBeFalse();

    expect(app(PaymentMethodInstaller::class)->deactivate())->toBeTrue()
        ->and((bool) Seiger\sCommerce\Models\sPaymentMethod::query()->where('name', 'giftcard')->value('active'))->toBeFalse();
});

it('frees a held card when only the pay form is rendered after the method went off', function (string $how) {
    $card = avoucherCard(5000);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherScOrder(4000);
    avoucherSwitchOff($this->app, $how);

    expect(avoucherMethod()->payButton($order->identifier))->toBe('')
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);
})->with(['setting' => 'setting', 'inactive method row' => 'row']);

it('refuses to pay and drops the holds of a card entered before the method went off', function (string $how) {
    $card = avoucherCard(5000);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherScOrder(4000);
    avoucherSwitchOff($this->app, $how);

    $result = avoucherMethod()->processPayment(avoucherCheckoutData($order, ['giftcard_code' => $card['code']]));

    expect($result['success'])->toBeFalse()
        ->and(avoucherMethod()->validatePayment([]))->toBeFalse()
        ->and(avoucherLedger($order))->toHaveCount(0)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000);
})->with(['setting' => 'setting', 'inactive method row' => 'row']);

it('still credits back a card payment on cancel and on refund while the method is off', function (string $how) {
    $card = avoucherCard(5000);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherScOrder(4000);
    avoucherMethod()->processPayment(avoucherCheckoutData($order));
    $other = avoucherCard(3000);
    avoucherRedeemer()->apply($other['code']);
    $second = avoucherScOrder(1000);
    avoucherMethod()->processPayment(avoucherCheckoutData($second));
    avoucherSwitchOff($this->app, $how);

    $this->app->make('events')->dispatch('sCommerce.OrderCancelled', [['orderId' => $order->getKey()]]);
    $credits = app(OrderRefunds::class)->refund($second->fresh(), 400, 'ref-1', 'admin');

    expect(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(avoucherLedger($order))->toHaveCount(2)
        ->and($credits)->toHaveCount(1)
        ->and(avoucherCardRow($other['id'])->balance_minor)->toBe(2400);
})->with(['setting' => 'setting', 'inactive method row' => 'row']);

it('keeps the method available when its row is active or missing', function () {
    $card = avoucherCard(5000);
    expect(avoucherRedeemer()->enabled())->toBeTrue();

    app(PaymentMethodInstaller::class)->install();

    expect(avoucherRedeemer()->apply($card['code'])->ok())->toBeTrue();
});

function avoucherRowState(): array
{
    $row = DB::table('s_payment_methods')->where('name', 'giftcard')->first();

    return [(bool) $row->active, json_decode((string) $row->settings, true) ?: []];
}

it('switches the method row off while redemption is off and back on only when it did so', function () {
    $installer = app(PaymentMethodInstaller::class);
    $installer->install();

    expect($installer->sync(true))->toBeFalse()
        ->and($installer->sync(false))->toBeTrue()
        ->and(avoucherRowState())->toBe([false, []])
        ->and($installer->sync(false))->toBeFalse()
        ->and($installer->sync(true))->toBeTrue()
        ->and(avoucherRowState())->toBe([true, []]);
});

it('keeps the marker and the row flag together when a write fails between them, and locks the row in a transaction', function () {
    $installer = app(PaymentMethodInstaller::class);
    $installer->install();
    $levels = [];
    DB::listen(function ($query) use (&$levels) {
        $levels[] = [$query->sql, DB::transactionLevel()];
        if (str_starts_with($query->sql, 'update "s_payment_methods"')) {
            throw new RuntimeException('write failed');
        }
    });

    expect(fn () => $installer->sync(false))->toThrow(RuntimeException::class)
        ->and(DB::table('avoucher_method_marks')->count())->toBe(0)
        ->and(avoucherRowState()[0])->toBeTrue()
        ->and(max(array_column($levels, 1)))->toBe(1);

    // Same for the admin's switch-off: the row flag and the marker are written together.
    expect(fn () => $installer->deactivate())->toThrow(RuntimeException::class)
        ->and(avoucherRowState()[0])->toBeTrue();
});

it('leaves a row an admin switched off alone when redemption comes back', function () {
    $installer = app(PaymentMethodInstaller::class);
    $installer->install();
    $installer->sync(false);
    $installer->deactivate();

    expect($installer->sync(true))->toBeFalse()
        ->and(avoucherRowState()[0])->toBeFalse();

    $installer->install(['active' => false]);
    DB::table('s_payment_methods')->where('name', 'giftcard')->update(['active' => false]);
    expect($installer->sync(false))->toBeFalse()
        ->and($installer->sync(true))->toBeFalse();
});

it('treats an admin saving the row inactive after the auto-off as their decision', function () {
    $installer = app(PaymentMethodInstaller::class);
    $installer->install();
    $installer->sync(false);
    // The sCommerce manager save: inactive again, but updated_at moves.
    DB::table('s_payment_methods')->where('name', 'giftcard')->update(['active' => false, 'updated_at' => '2031-01-01 00:00:00']);

    expect($installer->sync(false))->toBeFalse()
        ->and(DB::table('avoucher_method_marks')->count())->toBe(0)
        ->and($installer->sync(true))->toBeFalse()
        ->and(avoucherRowState()[0])->toBeFalse();
});

it('runs no transaction and no lock on a boot with nothing to change', function () {
    $installer = app(PaymentMethodInstaller::class);
    $installer->install();
    $installer->sync(false);
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = [$query->sql, DB::transactionLevel()];
    });

    expect($installer->sync(false))->toBeFalse()
        ->and(array_filter($queries, fn ($q) => $q[1] > 0 || stripos($q[0], 'for update') !== false))->toBe([]);

    app(PaymentMethodInstaller::class)->deactivate();
    $queries = [];
    expect($installer->sync(true))->toBeFalse()
        ->and(array_filter($queries, fn ($q) => $q[1] > 0))->toBe([]);
});

it('restores the row after an admin save wiped the row settings', function () {
    $installer = app(PaymentMethodInstaller::class);
    $installer->install();
    $installer->sync(false);
    DB::table('s_payment_methods')->where('name', 'giftcard')->update(['settings' => json_encode(['x' => 1])]);

    expect($installer->sync(true))->toBeTrue()
        ->and(avoucherRowState())->toBe([true, ['x' => 1]]);
});

it('still honours a marker an earlier version wrote into the row settings', function () {
    $installer = app(PaymentMethodInstaller::class);
    $installer->install();
    DB::table('s_payment_methods')->where('name', 'giftcard')
        ->update(['active' => false, 'settings' => json_encode(['avoucher_auto_off' => true])]);

    expect($installer->sync(true))->toBeTrue()
        ->and(avoucherRowState())->toBe([true, []]);
});

it('syncs nothing without a row', function () {
    expect(app(PaymentMethodInstaller::class)->sync(false))->toBeFalse();
});

it('refuses a pay-link payment with the usual answer once the method is off', function () {
    $card = avoucherCard(5000);
    $order = avoucherScOrder(4000);
    app(PaymentMethodInstaller::class)->install();
    avoucherSwitchOff($this->app, 'setting');
    app(PaymentMethodInstaller::class)->sync(false);

    $result = avoucherMethod()->processPayment(['order' => $order->identifier, 'giftcard_code' => $card['code']]);

    expect($result['success'])->toBeFalse()
        ->and($result['message'])->not->toBe('')
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(avoucherRowState()[0])->toBeFalse()
        ->and(avoucherMethod()->validatePayment([]))->toBeFalse();
});

it('deactivates the row before the marker migration ran', function () {
    app(PaymentMethodInstaller::class)->install();
    Schema::drop('avoucher_method_marks');

    expect(app(PaymentMethodInstaller::class)->deactivate())->toBeTrue()
        ->and(avoucherRowState()[0])->toBeFalse()
        ->and(app(PaymentMethodInstaller::class)->sync(false))->toBeFalse();
});

it('drops a marker that recorded no updated_at when an admin saved the row afterwards', function () {
    $installer = app(PaymentMethodInstaller::class);
    $installer->install();
    DB::table('s_payment_methods')->where('name', 'giftcard')->update(['updated_at' => null]);
    $installer->sync(false);
    DB::table('s_payment_methods')->where('name', 'giftcard')->update(['updated_at' => '2026-12-11 10:00:00']);

    expect($installer->sync(true))->toBeFalse()
        ->and(avoucherRowState()[0])->toBeFalse()
        ->and(DB::table('avoucher_method_marks')->count())->toBe(0);
});
