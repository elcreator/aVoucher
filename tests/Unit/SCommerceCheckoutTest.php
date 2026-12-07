<?php

require_once __DIR__ . '/../Support/FakeModels.php';
require_once __DIR__ . '/../Support/SCommerceStubs.php';

use AvoucherTests\Fake\FakeOrder;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Elcreator\aVoucher\SCommerce\GiftCardBridge;
use Elcreator\aVoucher\SCommerce\GiftCardCheckout;
use Elcreator\aVoucher\SCommerce\GiftCardPaymentMethod;
use Elcreator\aVoucher\SCommerce\OrderRefunds;
use Elcreator\aVoucher\SCommerce\PaymentMethodInstaller;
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
        ->and($ledger[0]->provider)->toBe('giftcard')
        ->and($ledger[0]->provider_ref)->toBe($hold->uuid)
        ->and($ledger[0]->kind)->toBe('final')
        ->and($ledger[0]->status)->toBe('captured')
        ->and($ledger[0]->amount)->toEqual('40.00')
        ->and(json_decode($ledger[0]->metadata, true))->toBe(['environment' => 'live', 'card' => '****-' . $hold->last4, 'issuer' => 'shop', 'source' => 'avoucher'])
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
        ->and($ledger[1]->provider)->toBe('giftcard')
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
        ->and(GiftCardCheckout::provider('live'))->toBe('giftcard')
        ->and(GiftCardCheckout::provider('test'))->toBe('giftcard-test');
});
