<?php

require_once __DIR__ . '/../Support/FakeModels.php';

use AvoucherTests\Fake\FakePromoOrder;
use Carbon\Carbon;
use Elcreator\aVoucher\Promo\PromoRedeemer;
use Elcreator\aVoucher\Promo\PromoRefused;
use Elcreator\aVoucher\Promo\PromoRepository;
use Elcreator\aVoucher\Promo\PromoUsage;
use Elcreator\aVoucher\SCommerce\PromoBridge;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->app = avoucherBoot();
    $this->app->instance('events', new Dispatcher($this->app));

    Schema::create('s_orders', function (Blueprint $t) {
        $t->id();
        $t->string('identifier')->default('');
        $t->integer('user_id')->default(0);
        $t->text('user_info')->nullable();
        $t->text('products')->nullable();
        $t->text('delivery_info')->nullable();
        $t->text('payment_info')->nullable();
        $t->decimal('cost', 12, 5)->default(0);
        $t->char('currency', 3)->default('EUR');
        $t->integer('payment_status')->default(0);
        $t->integer('status')->default(1);
        $t->text('meta')->nullable();
        $t->text('totals')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('s_product_category', function (Blueprint $t) {
        $t->integer('product');
        $t->integer('category');
    });
    Schema::create('site_content', function (Blueprint $t) {
        $t->id();
        $t->integer('parent')->default(0);
    });

    PromoBridge::register($this->app, FakePromoOrder::class);
});

function avoucherPromotion(array $data = [], string $code = 'SUMMER10'): object
{
    $promos = app(PromoRepository::class);
    $promotion = $promos->create($data + ['name' => 'Summer', 'type' => 'percent', 'percent_bp' => 1000], 'test');
    $promos->addChosenCode((int) $promotion->id, $code, 'test');

    return $promotion;
}

/** An unsaved order as sCommerce builds it before `sCommerce.BeforeOrderCreate`: 2 shirts (40.00), a gift card (25.00), 5.00 delivery. */
function avoucherNewOrder(array $lines = [], float $delivery = 5.0, array $user = ['email' => 'ann@example.test'], int $userId = 0, ?array $totals = null): FakePromoOrder
{
    $lines = $lines ?: [
        ['id' => 1, 'product_id' => 1, 'option_id' => 0, 'line_key' => '1:0', 'sku' => 'SHIRT', 'product_sku' => 'SHIRT', 'quantity' => 2, 'priceAsFloat' => 20.0, 'sumAsFloat' => 40.0],
        ['id' => 9, 'product_id' => 9, 'option_id' => 0, 'line_key' => '9:0', 'sku' => 'GIFT-25', 'product_sku' => 'GIFT-25', 'quantity' => 1, 'priceAsFloat' => 25.0, 'sumAsFloat' => 25.0],
    ];
    $order = new FakePromoOrder();
    $order->identifier = 'ord-' . bin2hex(random_bytes(8));
    $order->user_id = $userId;
    $order->user_info = $user;
    $order->products = $lines;
    $order->delivery_info = ['method' => 'courier', 'cost' => $delivery];
    $order->cost = array_sum(array_column($lines, 'sumAsFloat')) + $delivery;
    $order->currency = 'EUR';
    $order->meta = ['integration' => ['environment' => 'live', 'actorId' => $userId]];

    if ($totals !== null) {
        $order->totals = $totals;
    }

    return $order;
}

/** Dispatches `sCommerce.BeforeOrderCreate` as checkout does, then saves the order like saveOrder(). */
function avoucherPlace(FakePromoOrder $order): FakePromoOrder
{
    app('events')->dispatch(PromoBridge::BEFORE_CREATE, [['order' => $order, 'data' => [], 'source' => 'storefront']]);
    $order->save();

    return $order->fresh();
}

/** An order event as sCommerce dispatches it after commit. */
function avoucherOrderEvent(string $event, FakePromoOrder $order, array $extra = []): void
{
    $order = $order->fresh() ?? $order;
    app('events')->dispatch($event, [[
        'orderId' => $order->getKey(),
        'order' => $order,
        'paymentStatus' => (int) $order->payment_status,
        'status' => (int) $order->status,
        'environment' => ($order->meta['integration']['environment'] ?? 'live'),
    ] + $extra]);
}

function avoucherPromoRow(): object
{
    return DB::table('avoucher_promotions')->orderBy('id')->first();
}

it('lowers the order cost by the discount before it is saved, never touching gift cards or shipping', function () {
    avoucherPromotion();
    $use = app(PromoRedeemer::class)->apply('SUMMER10')->promo->use;

    $order = avoucherPlace(avoucherNewOrder());
    $promo = $order->meta['avoucher']['promo'];

    // 10 % of the 40.00 shirts only: 70.00 - 4.00.
    expect((float) $order->cost)->toBe(66.0)
        ->and($promo['total'])->toBe('4.00')
        ->and($promo['lines'])->toBe(['1:0' => ['discount' => '4.00']])
        ->and($promo['shipping'])->toBe('0.00')
        ->and($promo['cost_before'])->toBe('70.00')
        ->and($promo['codes'][0])->toMatchArray(['use' => $use->uuid, 'code' => 'SUMMER10', 'offer' => '10 %', 'discount' => '4.00'])
        ->and($order->totals)->toEqual(['discount_gross' => 4.0])
        // The checkout context sCommerce stored stays as it was.
        ->and($order->meta['integration'])->toBe(['environment' => 'live', 'actorId' => 0])
        ->and(app(PromoUsage::class)->find($use->uuid)->discount_minor)->toBe(400);
});

it('takes the tax part of the discount off the tax data, so tax follows the discounted base', function () {
    avoucherPromotion();
    app(PromoRedeemer::class)->apply('SUMMER10');
    $lines = [
        ['product_id' => 1, 'line_key' => '1:0', 'sku' => 'SHIRT', 'quantity' => 1, 'sumAsFloat' => 123.0, 'tax_rate' => 23.0, 'tax_amount' => 23.0, 'prices_include_tax' => true],
        ['product_id' => 2, 'line_key' => '2:0', 'sku' => 'BOOK', 'quantity' => 1, 'sumAsFloat' => 105.0, 'tax_rate' => 5.0, 'tax_amount' => 5.0, 'prices_include_tax' => true],
    ];
    $totals = ['subtotal_gross' => 228.0, 'tax_total' => 28.0, 'grand_total' => 228.0, 'prices_include_tax' => true];

    $order = avoucherPlace(avoucherNewOrder($lines, 0.0, totals: $totals));
    $promo = $order->meta['avoucher']['promo'];

    // 10 % off each line: 12.30 (net 10.00, VAT 2.30) and 10.50 (net 10.00, VAT 0.50).
    expect((float) $order->cost)->toBe(205.2)
        ->and($promo['lines'])->toEqual([
            '1:0' => ['discount' => '12.30', 'discount_net' => '10.00', 'tax_rate' => 23.0],
            '2:0' => ['discount' => '10.50', 'discount_net' => '10.00', 'tax_rate' => 5.0],
        ])
        ->and($promo['tax_adjusted'])->toBeTrue()
        ->and($order->totals['discount_gross'])->toBe(22.8)
        ->and($order->totals['grand_total'])->toBe(205.2)
        ->and($order->totals['tax_total'])->toBe(25.2)
        ->and($order->totals['subtotal_gross'])->toEqual(228.0)
        ->and(array_column($order->products, 'tax_amount'))->toBe([20.7, 4.5])
        // The tax bases: 100.00 - 10.00 and 100.00 - 10.00.
        ->and(round(123.0 - 23.0 - 10.0, 2))->toBe(90.0);
});

it('leaves foreign tax data alone when a discounted line has no rate', function () {
    avoucherPromotion();
    app(PromoRedeemer::class)->apply('SUMMER10');

    $order = avoucherPlace(avoucherNewOrder(totals: ['tax_total' => 9.0, 'grand_total' => 70.0]));

    expect($order->totals)->toEqual(['tax_total' => 9.0, 'grand_total' => 66.0, 'discount_gross' => 4.0])
        ->and($order->meta['avoucher']['promo']['tax_adjusted'])->toBeFalse();
});

it('discounts shipping only when the promotion says so, down to zero at most', function () {
    avoucherPromotion(['type' => 'fixed', 'amount_minor' => 10000, 'currency' => 'EUR', 'include_shipping' => true, 'percent_bp' => null], 'ALLFREE');
    app(PromoRedeemer::class)->apply('ALLFREE');

    $order = avoucherPlace(avoucherNewOrder());

    // 40.00 shirts + 5.00 delivery; the 25.00 gift card is still paid in full.
    expect((float) $order->cost)->toBe(25.0)
        ->and($order->meta['avoucher']['promo']['shipping'])->toBe('5.00')
        ->and($order->meta['avoucher']['promo']['total'])->toBe('45.00');
});

it('resolves category scope from sCommerce, including parent categories', function () {
    DB::table('site_content')->insert([['id' => 3, 'parent' => 0], ['id' => 7, 'parent' => 3]]);
    DB::table('s_product_category')->insert(['product' => 1, 'category' => 7]);
    avoucherPromotion(['category_ids' => [3]], 'SHOES');
    app(PromoRedeemer::class)->apply('SHOES');

    $order = avoucherPlace(avoucherNewOrder());

    expect($order->meta['avoucher']['promo']['lines'])->toBe(['1:0' => ['discount' => '4.00']]);
});

it('stops the order instead of charging more when the code no longer applies', function () {
    avoucherPromotion(['min_subtotal_minor' => 5000, 'currency' => 'EUR']);
    app(PromoRedeemer::class)->apply('SUMMER10');
    $order = avoucherNewOrder();

    $e = avoucherCaught(fn () => app('events')->dispatch(PromoBridge::BEFORE_CREATE, [['order' => $order, 'data' => [], 'source' => 'storefront']]));

    // An InvalidArgumentException: processOrder() and quickOrder() answer with its message.
    expect($e)->toBeInstanceOf(PromoRefused::class)
        ->and($e)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($e->errorCode)->toBe('PROMO_MIN_SUBTOTAL')
        ->and($e->getMessage())->toStartWith('Your order was not placed.')
        ->and($e->getMessage())->toContain('minimum value')
        ->and((float) $order->cost)->toBe(70.0);
});

it('stops the order when the reserved code was voided or expired after it was entered', function (array $change) {
    avoucherPromotion();
    $use = app(PromoRedeemer::class)->apply('SUMMER10')->promo->use;
    DB::table('avoucher_codes')->where('id', $use->code_id)->update($change);
    $order = avoucherNewOrder();

    $e = avoucherCaught(fn () => app('events')->dispatch(PromoBridge::BEFORE_CREATE, [['order' => $order, 'data' => [], 'source' => 'storefront']]));

    expect($e)->toBeInstanceOf(PromoRefused::class)
        ->and($e->errorCode)->toBe(PromoRedeemer::INVALID)
        ->and((float) $order->cost)->toBe(70.0)
        // Nothing was confirmed for the order.
        ->and(app(PromoUsage::class)->find($use->uuid)->order_ref)->toBeNull();
})->with([
    'voided' => [['status' => 'void']],
    'expired' => [fn () => ['expires_at' => Carbon::now()->subMinute()]],
]);

it('applies nothing to an order without codes in the session', function () {
    avoucherPromotion();

    $order = avoucherPlace(avoucherNewOrder());

    expect((float) $order->cost)->toBe(70.0)
        ->and($order->meta)->not->toHaveKey('avoucher')
        ->and($order->totals)->toBeNull();
});

it('applying the code twice does not double the discount', function () {
    avoucherPromotion();
    app(PromoRedeemer::class)->apply('SUMMER10');
    app(PromoRedeemer::class)->apply('SUMMER10');

    $order = avoucherPlace(avoucherNewOrder());

    expect((float) $order->cost)->toBe(66.0)
        ->and($order->meta['avoucher']['promo']['uses'])->toHaveCount(1);
});

it('counts the use exactly once when the order is paid, whatever the events repeat', function () {
    avoucherPromotion();
    $use = app(PromoRedeemer::class)->apply('SUMMER10')->promo->use;
    $order = avoucherPlace(avoucherNewOrder());

    avoucherOrderEvent(PromoBridge::CREATED, $order);
    avoucherOrderEvent(PromoBridge::CREATED, $order);
    $attached = app(PromoUsage::class)->find($use->uuid);
    $order->forceFill(['payment_status' => 3])->save();
    avoucherOrderEvent(PromoBridge::PAYMENT_STATUS, $order);
    avoucherOrderEvent(PromoBridge::PAYMENT_STATUS, $order);
    $promotion = avoucherPromoRow();

    expect($attached->status)->toBe(PromoUsage::ATTACHED)
        ->and($attached->order_local_id)->toBe((string) $order->getKey())
        ->and($attached->expires_at)->toBeNull()
        ->and(app(PromoUsage::class)->find($use->uuid)->status)->toBe(PromoUsage::USED)
        ->and($promotion->used_count)->toBe(1)
        ->and($promotion->reserved_count)->toBe(0)
        ->and((int) DB::table('avoucher_promo_codes')->value('used_count'))->toBe(1)
        ->and($_SESSION['aVoucher']['promos'])->toBe([])
        ->and(app(PromoRepository::class)->stats()[0])->toMatchArray(['used' => 1, 'reserved' => 0, 'given' => ['4.00 EUR']]);
});

it('counts an order paid during checkout from its single merged OrderCreated event', function () {
    avoucherPromotion();
    app(PromoRedeemer::class)->apply('SUMMER10');
    $order = avoucherPlace(avoucherNewOrder());
    $order->forceFill(['payment_status' => 3])->save();

    avoucherOrderEvent(PromoBridge::CREATED, $order);

    expect(avoucherPromoRow()->used_count)->toBe(1);
});

it('keeps the use of an unpaid order past the checkout time, and releases it when the order is cancelled', function () {
    avoucherPromotion(['max_uses' => 1]);
    $use = app(PromoRedeemer::class)->apply('SUMMER10')->promo->use;
    $order = avoucherPlace(avoucherNewOrder());
    avoucherOrderEvent(PromoBridge::CREATED, $order);

    Carbon::setTestNow(Carbon::now()->addDays(3));
    $swept = app(PromoUsage::class)->sweep();
    AvoucherVisitor::as('sess-b');
    $other = app(PromoRedeemer::class)->apply('SUMMER10');
    Carbon::setTestNow();

    $order->forceFill(['status' => 9])->save();
    avoucherOrderEvent(PromoBridge::CANCELLED, $order);
    $after = app(PromoRedeemer::class)->apply('SUMMER10');

    expect($swept)->toBe(0)
        ->and($other->error)->toBe(PromoRedeemer::EXHAUSTED)
        ->and(app(PromoUsage::class)->find($use->uuid)->status)->toBe(PromoUsage::RELEASED)
        ->and($after->ok())->toBeTrue();
});

it('gives a counted use back when its paid order is cancelled or deleted', function () {
    avoucherPromotion();
    app(PromoRedeemer::class)->apply('SUMMER10');
    $first = avoucherPlace(avoucherNewOrder());
    $first->forceFill(['payment_status' => 3])->save();
    avoucherOrderEvent(PromoBridge::CREATED, $first);

    AvoucherVisitor::as('sess-b');
    app(PromoRedeemer::class)->apply('SUMMER10');
    $second = avoucherPlace(avoucherNewOrder());
    avoucherOrderEvent(PromoBridge::CREATED, $second);

    avoucherOrderEvent(PromoBridge::CANCELLED, $first);
    $second->delete();
    avoucherOrderEvent(PromoBridge::DELETED, $second, ['forced' => false]);
    $promotion = avoucherPromoRow();

    expect(DB::table('avoucher_promo_uses')->orderBy('id')->pluck('status')->all())->toBe([PromoUsage::CANCELLED, PromoUsage::RELEASED])
        ->and($promotion->used_count)->toBe(0)
        ->and($promotion->reserved_count)->toBe(0);
});

it('limits guests per keyed email at order time', function () {
    avoucherPromotion(['max_uses_per_customer' => 1]);
    app(PromoRedeemer::class)->apply('SUMMER10');
    $first = avoucherPlace(avoucherNewOrder(user: ['email' => 'Ann@Example.test']));
    $first->forceFill(['payment_status' => 3])->save();
    avoucherOrderEvent(PromoBridge::CREATED, $first);

    // Another session is another customer at entry; the order's email is the same customer.
    AvoucherVisitor::as('sess-b');
    $entry = app(PromoRedeemer::class)->apply('SUMMER10');
    $e = avoucherCaught(fn () => avoucherPlace(avoucherNewOrder(user: ['email' => 'ann@example.test'])));
    $other = avoucherPlace(avoucherNewOrder(user: ['email' => 'bob@example.test']));

    expect($entry->ok())->toBeTrue()
        ->and($e)->toBeInstanceOf(PromoRefused::class)
        ->and($e->errorCode)->toBe(PromoRedeemer::CUSTOMER_LIMIT)
        ->and((float) $other->cost)->toBe(66.0)
        ->and(json_encode([DB::table('avoucher_promo_uses')->get(), DB::table('avoucher_promo_customers')->get(), DB::table('avoucher_journal')->get()]))->not->toContain('ann@');
});

it('takes an expired reservation again at order time when a slot is free', function () {
    avoucherPromotion(['max_uses' => 1]);
    $old = app(PromoRedeemer::class)->apply('SUMMER10')->promo->use;

    Carbon::setTestNow(Carbon::now()->addMinutes(31));
    $order = avoucherPlace(avoucherNewOrder());
    Carbon::setTestNow();
    $renewed = $order->meta['avoucher']['promo']['uses'][0];

    expect($renewed)->not->toBe($old->uuid)
        ->and((float) $order->cost)->toBe(66.0)
        ->and(app(PromoUsage::class)->find($old->uuid)->status)->toBe(PromoUsage::EXPIRED)
        ->and(app(PromoUsage::class)->find($renewed)->status)->toBe(PromoUsage::RESERVED)
        ->and($_SESSION['aVoucher']['promos'])->toBe([$renewed])
        ->and(avoucherPromoRow()->reserved_count)->toBe(1);
});

it('refuses the order when another checkout took the last use after the reservation expired', function () {
    avoucherPromotion(['max_uses' => 1]);
    app(PromoRedeemer::class)->apply('SUMMER10');

    Carbon::setTestNow(Carbon::now()->addMinutes(31));
    AvoucherVisitor::as('sess-b');
    $winner = app(PromoRedeemer::class)->apply('SUMMER10');
    AvoucherVisitor::as('sess-a');
    $order = avoucherNewOrder();
    $lost = avoucherCaught(fn () => avoucherPlace($order));
    Carbon::setTestNow();

    expect($winner->ok())->toBeTrue()
        ->and($lost)->toBeInstanceOf(PromoRefused::class)
        ->and($lost->errorCode)->toBe(PromoRedeemer::EXHAUSTED)
        ->and((float) $order->cost)->toBe(70.0)
        ->and(avoucherPromoRow()->reserved_count)->toBe(1);
});

it('catches up with missed order events in the release command', function () {
    avoucherPromotion();
    app(PromoRedeemer::class)->apply('SUMMER10');
    $paid = avoucherPlace(avoucherNewOrder());
    avoucherOrderEvent(PromoBridge::CREATED, $paid);
    AvoucherVisitor::as('sess-b');
    app(PromoRedeemer::class)->apply('SUMMER10');
    $gone = avoucherPlace(avoucherNewOrder());
    avoucherOrderEvent(PromoBridge::CREATED, $gone);

    // Changes that dispatched no event (e.g. a direct query).
    DB::table('s_orders')->where('id', $paid->getKey())->update(['payment_status' => 3]);
    DB::table('s_orders')->where('id', $gone->getKey())->update(['deleted_at' => Carbon::now()]);
    $command = new Elcreator\aVoucher\Console\ReleaseHoldsCommand();
    $command->setLaravel($this->app);
    $tester = new Symfony\Component\Console\Tester\CommandTester($command);
    $tester->execute([]);

    expect($tester->getDisplay())->toContain('counted 1 and gave back 1 promo use(s)')
        ->and(DB::table('avoucher_promo_uses')->orderBy('id')->pluck('status')->all())->toBe([PromoUsage::USED, PromoUsage::RELEASED]);
});

it('binds and counts a use whose OrderCreated never arrived, through the order identifier', function () {
    avoucherPromotion(['max_uses' => 1]);
    $use = app(PromoRedeemer::class)->apply('SUMMER10')->promo->use;
    $order = avoucherPlace(avoucherNewOrder());
    DB::table('s_orders')->where('id', $order->getKey())->update(['payment_status' => 3]);

    // The request died before the buffered order events; the reservation expires meanwhile.
    Carbon::setTestNow(Carbon::now()->addHour());
    $command = new Elcreator\aVoucher\Console\ReleaseHoldsCommand();
    $command->setLaravel($this->app);
    $tester = new Symfony\Component\Console\Tester\CommandTester($command);
    $tester->execute([]);
    Carbon::setTestNow();
    $row = app(PromoUsage::class)->find($use->uuid);

    expect($row->order_ref)->toBe($order->identifier)
        ->and($row->order_local_id)->toBe((string) $order->getKey())
        ->and($row->status)->toBe(PromoUsage::USED)
        ->and($tester->getDisplay())->toContain('1 promo reservation(s)')->toContain('counted 1')
        ->and(avoucherPromoRow()->used_count)->toBe(1)
        ->and(avoucherPromoRow()->reserved_count)->toBe(0);
});

it('records test orders apart in the statistics', function () {
    avoucherPromotion();
    app(PromoRedeemer::class)->apply('SUMMER10');
    $order = avoucherNewOrder();
    $order->meta = ['integration' => ['environment' => 'test', 'actorId' => 7]];
    $order = avoucherPlace($order);
    $order->forceFill(['payment_status' => 3])->save();
    avoucherOrderEvent(PromoBridge::CREATED, $order);

    expect(app(PromoUsage::class)->forOrder('scommerce', (string) $order->getKey())[0]->environment)->toBe('test')
        ->and(app(PromoRepository::class)->stats()[0]['test_orders'])->toBe(1);
});

it('never lets an order event listener fail the shop', function () {
    DB::statement('DROP TABLE avoucher_promo_uses');
    $order = new FakePromoOrder(['meta' => ['avoucher' => ['promo' => ['uses' => ['0192a4f0-7c1e-7d3a-9b1e-000000000009']]]]]);
    $order->id = 5;

    expect(fn () => avoucherOrderEvent(PromoBridge::CREATED, $order))->not->toThrow(Throwable::class);
});
