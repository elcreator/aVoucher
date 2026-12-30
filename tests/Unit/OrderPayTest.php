<?php

/**
 * Paying a placed order with a gift card and its rest with another method, on sCommerce 1.4.2 and on its
 * successor (master 7d299b8), whose pay link takes only the saved method and passes no field on.
 */

require_once __DIR__ . '/../Support/FakeModels.php';
require_once __DIR__ . '/../Support/SCommerceStubs.php';
require_once __DIR__ . '/../Support/PayMethods.php';

use AvoucherTests\Fake\FakeOrder;
use AvoucherTests\Fake\FakeUpdatedOrder;
use AvoucherTests\Fake\CashMethod;
use AvoucherTests\Fake\GatewayMethod;
use AvoucherTests\Fake\WholeOrderMethod;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aVoucher\SCommerce\GiftCardBridge;
use Elcreator\aVoucher\SCommerce\GiftCardCheckout;
use Elcreator\aVoucher\SCommerce\GiftCardPaymentMethod;
use Elcreator\aVoucher\SCommerce\OrderPay;
use Elcreator\aVoucher\SCommerce\PayableOrders;
use Elcreator\aVoucher\Storefront\OrderPayController;
use Elcreator\aVoucher\Storefront\OrderPaySnippet;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Seiger\sCommerce\Checkout\sCheckout;
use Seiger\sCommerce\Models\sPaymentMethod;
use Seiger\sCommerce\Payment\LedgerEntry;
use Seiger\sCommerce\Payment\PaymentFlow;

beforeEach(function () {
    $this->app = avoucherBoot();
    $this->app->instance('events', new Dispatcher($this->app));
    $this->app->instance('url', new class {
        public function route(string $name, mixed $parameters = []): string
        {
            return 'https://shop.example.test/' . implode('/', [$name, ...array_values((array) $parameters)]);
        }
    });
    // Evolution CMS's route() looks its manager routes up first.
    $this->app->instance('router', new class {
        public function getRoutes(): array
        {
            return [];
        }
    });
    PaymentFlow::$failIn = 0;
    GatewayMethod::$asked = [];
    GatewayMethod::$answer = ['success' => true, 'redirectTo' => 'https://pay.example.test/session'];

    Schema::create('s_orders', function (Blueprint $t) {
        $t->id();
        $t->unsignedInteger('user_id')->default(0);
        $t->string('identifier')->default('');
        $t->text('payment_info')->nullable();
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

    foreach ([['giftcard', '', GiftCardPaymentMethod::class, true], ['gate', '_card', GatewayMethod::class, true], ['gate', '_bank', GatewayMethod::class, true],
        ['gate', '_off', GatewayMethod::class, false], ['whole', '', WholeOrderMethod::class, true],
        ['cash', '', CashMethod::class, true]] as $position => [$name, $identifier, $class, $active]) {
        sPaymentMethod::query()->create(compact('name', 'identifier', 'class', 'active', 'position') + ['title' => ucfirst($name . $identifier)]);
    }
});

afterEach(function () {
    PaymentFlow::$updated = false;
});

/** The shop runs sCommerce 1.4.2, or its successor. */
function avoucherShopVersion(bool $updated): void
{
    PaymentFlow::$updated = $updated;
    sCheckout::$orderModel = $updated ? FakeUpdatedOrder::class : FakeOrder::class;
    GiftCardBridge::register(Illuminate\Container\Container::getInstance(), sCheckout::$orderModel);
}

function avoucherPlaced(string $method = 'gate_card', array $attributes = [], array $info = []): FakeOrder
{
    $order = new sCheckout::$orderModel();
    $order->forceFill($attributes + ['identifier' => 'Ord' . bin2hex(random_bytes(16)), 'cost' => 80, 'currency' => 'EUR', 'payment_info' => ['method' => $method] + $info,
        'meta' => ['integration' => ['environment' => 'live', 'actorId' => 0]]])->save();

    return $order->fresh();
}

function avoucherSavedMethod(FakeOrder $order): ?string
{
    return sCheckout::$orderModel::withTrashed()->find($order->getKey())->payment_info['method'] ?? null;
}

/** @return list<array{string, string}> provider and amount of the captured rows */
function avoucherPaidRows(FakeOrder $order): array
{
    return DB::table('s_order_payments')->where('order_id', $order->getKey())->where('status', 'captured')->orderBy('sequence')->get()
        ->map(static fn ($row) => [$row->provider, sprintf('%.2F', $row->amount)])->all();
}

/** An aFina payment of the order at a gateway, pending by default, as Finance stores it; a null stage as before stages were stored. */
function avoucherAttempt(FakeOrder $order, ?string $stage, int $minor = 8000, string $currency = 'EUR', string $status = 'pending'): string
{
    $uuid = '0192a4f0-7c1e-7d3a-9b1e-' . bin2hex(random_bytes(6));
    $row = ['uuid' => $uuid, 'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99', 'provider' => 'mock', 'environment' => 'live', 'account_key' => 'acct_demo',
        'commerce_source' => 'scommerce', 'order_local_type' => 'order', 'order_local_id' => (string) $order->getKey(), 'context' => '{}',
        'amount_minor' => $minor, 'currency' => $currency, 'method_code' => 'card', 'ledger_kind' => 'final', 'status' => $status, 'pending_stage' => $stage,
        'create_operation_key' => $uuid, 'correlation_id' => $uuid, 'created_at' => '2026-12-19 10:00:00', 'updated_at' => '2026-12-19 10:00:00'];
    DB::table('afina_payments')->insert(array_intersect_key($row, array_flip(Schema::getColumnListing('afina_payments'))));

    return $uuid;
}

/** Money aFina captured for the order whose row the shop's ledger does not have yet. */
function avoucherUnrecordedCapture(FakeOrder $order, int $minor): void
{
    DB::transaction(fn () => app(InternalPayments::class)->capture(new InternalCapture(source: 'giftcard', reference: 'elsewhere-' . bin2hex(random_bytes(4)),
        money: new Money($minor, 'EUR'), environment: 'live', ledgerKind: 'final', commerceSource: 'scommerce', orderLocalId: (string) $order->getKey(), methodCode: 'giftcard')));
}

/** aFina's locked read of the money on its way (skipped without it), or the older aFina's reading of submitted payments. */
function avoucherKernelRead(bool $locked): void
{
    if ($locked && !method_exists(PaymentQueries::class, 'onItsWay')) {
        test()->markTestSkipped('This aFina has no PaymentQueries::onItsWay().');
    }

    if (!$locked) {
        Illuminate\Container\Container::getInstance()->instance(PayableOrders::class, new PayableOrders(sCheckout::$orderModel, app(PaymentQueries::class), static fn (): int => 0, false));
    }
}

/** Runs $change once, just before the first order lock: a change between the request and the lock. */
function avoucherBeforeLock(Closure $change): void
{
    $done = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$done, $change): void {
        if (!$done && DB::transactionLevel() > 0 && str_contains($sql, 'from "s_orders"')) {
            $done = true;
            $change();
        }
    });
}

function avoucherPayRequest(array $fields, array $server = ['HTTP_ACCEPT' => 'application/json']): Request
{
    return Request::create('https://shop.example.test/avoucher/order/pay', 'POST', $fields, [], [], $server);
}

dataset('shop', ['sCommerce 1.4.2' => [false], 'sCommerce after 1.4.2' => [true]]);
dataset('kernel read', ['locked read' => [true], 'older aFina' => [false]]);

it('needs its own links because the updated pay link refuses another method and drops the code', function () {
    avoucherShopVersion(true);
    $card = avoucherCard(5000);
    $other = avoucherPlaced('gate_card');
    $own = avoucherPlaced('giftcard');

    expect(app(sCheckout::class)->payOrder('giftcard', ['order' => $other->identifier, 'giftcard_code' => $card['code']])['code'])->toBe(409)
        ->and(app(sCheckout::class)->payOrder('gate_card', ['order' => $own->identifier])['code'])->toBe(409)
        ->and(app(sCheckout::class)->payOrder('giftcard', ['order' => $own->identifier, 'giftcard_code' => $card['code']])['error_code'])->toBe(GiftCardCheckout::REQUIRED);
});

it('pays an order placed with another method by gift card, then the rest with the method of the order', function (bool $updated) {
    avoucherShopVersion($updated);
    $card = avoucherCard(5000);
    $order = avoucherPlaced('gate_card');

    $result = app(OrderPay::class)->giftCard($order->identifier, $card['code']);
    $rest = app(sCheckout::class)->payOrder('gate_card', ['order' => $order->identifier]);

    expect($result)->toMatchArray(['success' => true, 'message' => '50.00 EUR has been paid with your gift card.'])
        ->and($result['giftcard']['outstanding'])->toBe('30.00')
        ->and(avoucherPaidRows($order))->toBe([['giftcard-live', '50.00']])
        ->and(avoucherSavedMethod($order))->toBe('gate_card')
        ->and($rest['redirectTo'])->toBe('https://pay.example.test/session')
        ->and(GatewayMethod::$asked[0]['amount'])->toBe(30.0);
})->with('shop');

it('pays the rest after a gift card with a method the customer chooses', function (bool $updated) {
    avoucherShopVersion($updated);
    $schedule = [['id' => '1', 'kind' => 'final', 'amount' => 80, 'due' => 'checkout']];
    $order = avoucherPlaced('giftcard', [], ['schedule' => $schedule, 'afina_payment_id' => 'earlier']);
    app(OrderPay::class)->giftCard($order->identifier, avoucherCard(5000)['code']);

    $result = app(OrderPay::class)->other('gate_bank', ['order' => $order->identifier, 'payment_method' => 'gate_bank']);

    expect($result['redirectTo'])->toBe('https://pay.example.test/session')
        ->and(GatewayMethod::$asked)->toHaveCount(1)
        ->and(GatewayMethod::$asked[0]['amount'])->toBe(30.0)
        // The pay link of 1.4.2 never changed the order.
        ->and($order->fresh()->payment_info)->toEqual(['method' => $updated ? 'gate_bank' : 'giftcard', 'schedule' => $schedule, 'afina_payment_id' => 'earlier']);
})->with('shop');

it('charges once when either link is clicked twice', function (bool $updated) {
    avoucherShopVersion($updated);
    $card = avoucherCard(9000);
    $order = avoucherPlaced('gate_card');

    $first = app(OrderPay::class)->giftCard($order->identifier, $card['code']);
    $second = app(OrderPay::class)->giftCard($order->identifier, $card['code']);

    $rest = avoucherPlaced('giftcard');
    $writes = 0;
    DB::listen(function ($query) use (&$writes) {
        $writes += str_starts_with($query->sql, 'update "s_orders"') ? 1 : 0;
    });
    $clicks = [app(OrderPay::class)->other('gate_card', ['order' => $rest->identifier]), app(OrderPay::class)->other('gate_card', ['order' => $rest->identifier])];

    expect($first['success'])->toBeTrue()
        ->and($second)->toMatchArray(['success' => false, 'error_code' => GiftCardCheckout::NOTHING_DUE])
        ->and(avoucherPaidRows($order))->toBe([['giftcard-live', '80.00']])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(1000)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0)
        ->and(array_column($clicks, 'success'))->toBe([true, true])
        // The same request twice, which the method's intent makes one payment (aFina).
        ->and(GatewayMethod::$asked[0])->toBe(GatewayMethod::$asked[1])
        // The first click changes the method and ends its attempt; the second writes nothing.
        ->and($writes)->toBe($updated ? 2 : 0);
})->with('shop');

it('takes no card money for an order cancelled between the request and the lock', function () {
    avoucherShopVersion(true);
    $card = avoucherCard(5000);
    avoucherRedeemer()->apply($card['code']);
    $order = avoucherPlaced('gate_card');
    avoucherBeforeLock(fn () => DB::table('s_orders')->where('id', $order->getKey())->update(['status' => 9]));

    $result = app(OrderPay::class)->giftCard($order->identifier, null);

    expect($result)->toMatchArray(['success' => false, 'error_code' => GiftCardCheckout::NOTHING_DUE])
        ->and(avoucherPaidRows($order))->toBe([])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);
});

it('opens no payment and keeps the method of an order closed or paid between the request and the lock', function (array $change) {
    avoucherShopVersion(true);
    $order = avoucherPlaced('giftcard');
    avoucherBeforeLock(fn () => DB::table('s_orders')->where('id', $order->getKey())->update($change));

    expect(app(OrderPay::class)->other('gate_card', ['order' => $order->identifier]))->toMatchArray(['success' => false, 'error_code' => GiftCardCheckout::NOTHING_DUE])
        ->and(avoucherSavedMethod($order))->toBe('giftcard')
        ->and(GatewayMethod::$asked)->toBe([]);
})->with(['cancelled' => [['status' => 9]], 'returned' => [['status' => 12]], 'paid' => [['payment_status' => 3]], 'deleted' => [['deleted_at' => '2026-12-19 10:00:00']]]);

it('takes nothing for an order sCommerce no longer collects for', function (array $attributes, bool $refunded) {
    avoucherShopVersion(true);
    $card = avoucherCard(5000);
    $order = avoucherPlaced('gate_card', $attributes);

    if ($refunded) {
        $row = ['order_id' => $order->getKey(), 'currency' => 'EUR', 'provider' => 'p'];
        DB::table('s_order_payments')->insert([$row + ['sequence' => 1, 'kind' => 'final', 'status' => 'captured', 'amount' => 80, 'provider_ref' => 'a'],
            $row + ['sequence' => 2, 'kind' => 'refund', 'status' => 'refunded', 'amount' => 20, 'provider_ref' => 'b']]);
    }

    expect(app(OrderPay::class)->giftCard($order->identifier, $card['code'])['error_code'])->toBe(GiftCardCheckout::NOTHING_DUE)
        ->and(app(OrderPay::class)->other('gate_bank', ['order' => $order->identifier])['error_code'])->toBe(GiftCardCheckout::NOTHING_DUE)
        ->and((new GiftCardPaymentMethod(''))->payButton($order->identifier))->toBe('')
        ->and(avoucherSavedMethod($order))->toBe('gate_card')
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000);
})->with(['cancelled' => [['status' => 9], false], 'disputed' => [['payment_status' => 8], false], 'partly paid, amount unknown' => [['payment_status' => 2], false],
    'partly refunded' => [[], true]]);

it('lets only the customer of an account order pay it', function () {
    avoucherShopVersion(true);
    $card = avoucherCard(5000);
    $order = avoucherPlaced('giftcard', ['user_id' => 7]);
    $pay = app(OrderPay::class);
    $refused = [];

    foreach ([0, 8] as $user) {
        AvoucherTestCore::$webUser = $user;
        $refused[] = $pay->giftCard($order->identifier, $card['code'])['error_code'];
        $refused[] = $pay->other('gate_card', ['order' => $order->identifier])['error_code'];
        expect((new GiftCardPaymentMethod(''))->payButton($order->identifier))->toBe('');
    }

    AvoucherTestCore::$webUser = 7;

    foreach ([null, '', ['x'], (string) $order->getKey(), strtolower($order->identifier), $order->identifier . "\n"] as $identifier) {
        $refused[] = $pay->other('gate_card', ['order' => $identifier])['error_code'];
    }

    expect(array_unique($refused))->toBe([GiftCardCheckout::ORDER_NOT_FOUND])
        ->and(avoucherSavedMethod($order))->toBe('giftcard')
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0)
        ->and($pay->other('gate_card', ['order' => $order->identifier])['success'])->toBeTrue();
});

it('switches only to an enabled method that can take what is due', function (string $method, array $attributes, bool $partly) {
    avoucherShopVersion(true);
    $order = avoucherPlaced('giftcard', $attributes);

    if ($partly) {
        (new PaymentFlow())->record($order, new LedgerEntry('final', 'captured', 50.0, 'EUR', 'giftcard-live', 'r1'));
    }

    expect(app(OrderPay::class)->other($method, ['order' => $order->identifier])['error_code'])->toBe(OrderPay::METHOD_UNAVAILABLE)
        ->and(avoucherSavedMethod($order))->toBe('giftcard');
})->with(['switched off' => ['gate_off', [], false], 'unknown' => ['nope', [], false], 'gift card' => ['giftcard', [], false],
    'whole orders only' => ['whole', [], true], 'cash' => ['cash', [], false], 'another currency' => ['gate_card', ['currency' => 'USD'], false]]);

it('records the choice of a method that answers without a message', function () {
    avoucherShopVersion(true);
    $order = avoucherPlaced('giftcard');

    expect(app(OrderPay::class)->other('whole', ['order' => $order->identifier]))->toMatchArray(['success' => true, 'message' => 'Your payment method has been recorded.'])
        ->and(avoucherSavedMethod($order))->toBe('whole');
});

it('gives the order its method back when the payment is refused', function (array|Throwable $answer, ?string $saved) {
    avoucherShopVersion(true);
    $order = avoucherPlaced('cash', $saved === null ? ['payment_info' => []] : []);
    GatewayMethod::$answer = $answer;

    $result = app(OrderPay::class)->other('gate_card', ['order' => $order->identifier]);

    expect($result['success'])->toBeFalse()
        ->and(json_encode($result))->not->toContain('internal detail')
        ->and(GatewayMethod::$asked)->toHaveCount(1)
        ->and(avoucherSavedMethod($order))->toBe($saved);
})->with([
    'declined' => [['success' => false, 'message' => 'Declined'], 'cash'],
    'thrown' => [new RuntimeException('internal detail'), 'cash'],
    'no method before (quick order)' => [['success' => false, 'message' => 'Declined'], null],
]);

it('keeps the method of the attempt that opened its payment when attempts run at once', function (string $outer, bool $outerOpens, string $inner, bool $innerOpens, string $saved) {
    avoucherShopVersion(true);
    $order = avoucherPlaced('cash', [], ['afina_payment_id' => 'earlier']);
    $answer = static fn (bool $opens): array => $opens ? ['success' => true, 'redirectTo' => 'https://pay.example.test/session'] : ['success' => false, 'message' => 'Declined'];
    $results = [];
    GatewayMethod::$answer = function () use ($order, $answer, $outerOpens, $inner, $innerOpens, &$results): array {
        GatewayMethod::$answer = $answer($innerOpens);
        $results[] = app(OrderPay::class)->other($inner, ['order' => $order->identifier])['success'];

        return $answer($outerOpens);
    };

    $results[] = app(OrderPay::class)->other($outer, ['order' => $order->identifier])['success'];

    expect($results)->toBe([$innerOpens, $outerOpens])
        ->and($order->fresh()->payment_info)->toEqual(['method' => $saved, 'afina_payment_id' => 'earlier']);
})->with([
    'same method, the later one opens' => ['gate_card', false, 'gate_card', true, 'gate_card'],
    'same method, the earlier one opens' => ['gate_card', true, 'gate_card', false, 'gate_card'],
    'same method, both refused' => ['gate_card', false, 'gate_card', false, 'cash'],
    'another method, the later one opens' => ['gate_card', false, 'gate_bank', true, 'gate_bank'],
    'another method, the earlier one opens' => ['gate_card', true, 'gate_bank', false, 'gate_card'],
    'another method, both refused' => ['gate_card', false, 'gate_bank', false, 'cash'],
]);

it('goes back to the method of an earlier attempt that opened its payment while this one ran', function (bool $earlierOpens, string $saved) {
    avoucherShopVersion(true);
    $order = avoucherPlaced('cash');
    $decline = ['success' => false, 'message' => 'Declined'];
    $pay = fn (string $method) => app(OrderPay::class)->other($method, ['order' => $order->identifier]);
    // The earlier attempt ends inside the later one: a fiber waits at the provider.
    GatewayMethod::$answer = fn (): array => Fiber::suspend();
    $earlier = new Fiber(fn () => $pay('gate_card'));
    $earlier->start();
    GatewayMethod::$answer = function () use ($earlier, $earlierOpens, $decline): array {
        $earlier->resume($earlierOpens ? ['success' => true] : $decline);

        return $decline;
    };

    expect($pay('gate_bank')['success'])->toBeFalse()
        ->and($earlier->getReturn()['success'])->toBe($earlierOpens)
        ->and($order->fresh()->payment_info)->toBe(['method' => $saved]);
})->with(['opened' => [true, 'gate_card'], 'refused' => [false, 'cash']]);

it('keeps the method of an aFina payment opened meanwhile or with an unknown outcome', function (string $status, bool $through, string $saved) {
    avoucherShopVersion(true);
    $order = avoucherPlaced('cash');
    // Opened before this attempt: no reason to keep the new method.
    avoucherAttempt($order, 'awaiting_customer');
    GatewayMethod::$answer = function () use ($order, $status, $through): array {
        $open = function () use ($order, $status): array {
            DB::table('afina_payments')->where('uuid', avoucherAttempt($order, 'awaiting_customer'))->update(['status' => $status]);

            return ['success' => $status === 'pending'];
        };

        if ($through) {
            GatewayMethod::$answer = $open;
            // The saved method's own button posts to sCommerce, which leaves no mark of aVoucher.
            app(sCheckout::class)->payOrder('gate_card', ['order' => $order->identifier]);
        } else {
            $open();
        }

        return ['success' => false, 'message' => 'Failed'];
    };

    expect(app(OrderPay::class)->other('gate_card', ['order' => $order->identifier])['success'])->toBeFalse()
        ->and($order->fresh()->payment_info)->toBe(['method' => $saved]);
})->with(['opened through the sCommerce pay link' => ['pending', true, 'gate_card'], 'unknown outcome' => ['unknown', false, 'gate_card'],
    'proved failed' => ['failed', false, 'cash']]);

it('is not held up by an attempt that crashed', function () {
    avoucherShopVersion(true);
    $crashed = ['method' => 'gate_card', 'avoucher_switch' => ['from' => 'cash', 'after' => null, 'attempts' => [['dead', 'gate_card']]]];
    $pay = fn (FakeOrder $order, string $method): bool => app(OrderPay::class)->other($method, ['order' => $order->identifier])['success'];
    [$same, $other, $refused, $changed, $card] = array_map(static fn (): FakeOrder => avoucherPlaced('cash', ['payment_info' => $crashed]), range(1, 5));
    $changed->forceFill(['payment_info' => ['method' => 'cash'] + $crashed])->save();

    expect([$pay($same, 'gate_card'), $same->fresh()->payment_info])->toBe([true, ['method' => 'gate_card']])
        ->and([$pay($other, 'gate_bank'), $other->fresh()->payment_info])->toBe([true, ['method' => 'gate_bank']])
        ->and(app(sCheckout::class)->payOrder('gate_card', ['order' => $card->identifier])['success'])->toBeTrue()
        ->and(app(OrderPay::class)->giftCard($card->identifier, avoucherCard(5000)['code'])['success'])->toBeTrue();

    GatewayMethod::$answer = ['success' => false, 'message' => 'Declined'];

    // Whether the crashed attempt opened a payment is unknown: its method stays. A method set since by the shop is restored.
    expect([$pay($refused, 'gate_bank'), avoucherSavedMethod($refused)])->toBe([false, 'gate_card'])
        ->and([$pay($changed, 'gate_bank'), $changed->fresh()->payment_info])->toBe([false, ['method' => 'cash']]);
});

it('leaves a method the shop set during the attempt', function () {
    avoucherShopVersion(true);
    $order = avoucherPlaced('cash');
    GatewayMethod::$answer = function () use ($order): array {
        $order->fresh()->forceFill(['payment_info' => ['method' => 'gate_bank'] + $order->fresh()->payment_info])->save();

        return ['success' => false, 'message' => 'Declined'];
    };
    app(OrderPay::class)->other('gate_card', ['order' => $order->identifier]);

    expect(avoucherSavedMethod($order))->toBe('gate_bank');
});

it('leaves an opened payment page of another method alone, but waits for money on its way', function (bool $locked) {
    avoucherShopVersion(true);
    avoucherKernelRead($locked);
    $card = avoucherCard(1000);
    $opened = avoucherPlaced('gate_card');
    $attempt = avoucherAttempt($opened, 'awaiting_customer');
    $before = DB::table('afina_payments')->where('uuid', $attempt)->first();
    $submitted = avoucherPlaced('gate_card');
    avoucherAttempt($submitted, 'processing');
    // An older submitted payment counts too, not only the newest one.
    avoucherAttempt($submitted, 'awaiting_customer');

    expect(app(OrderPay::class)->other('gate_bank', ['order' => $opened->identifier])['success'])->toBeTrue()
        ->and(DB::table('afina_payments')->where('uuid', $attempt)->first())->toEqual($before)
        ->and(app(OrderPay::class)->other('gate_bank', ['order' => $submitted->identifier])['error_code'])->toBe(OrderPay::IN_PROGRESS)
        ->and(app(OrderPay::class)->giftCard($submitted->identifier, $card['code'])['error_code'])->toBe(OrderPay::IN_PROGRESS)
        ->and(avoucherSavedMethod($submitted))->toBe('gate_card')
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0)
        ->and(app(OrderPaySnippet::class)(['order' => $submitted->identifier]))->toContain('Your earlier payment is on its way.')->not->toContain('<form');
})->with('kernel read');

it('finds a submitted payment behind any number of newer attempts', function () {
    avoucherShopVersion(true);
    $card = avoucherCard(1000);
    $order = avoucherPlaced('gate_card');
    avoucherAttempt($order, 'processing');
    $newer = (array) DB::table('afina_payments')->where('uuid', avoucherAttempt($order, 'awaiting_customer'))->first();
    unset($newer['id']);

    // With the one above a full page of the kernel's largest size is newer.
    foreach (array_chunk(range(2, PaymentQueries::MAX_LIMIT), 25) as $chunk) {
        DB::table('afina_payments')->insert(array_map(static fn (int $n): array => ['uuid' => 'newer-' . $n, 'create_operation_key' => 'newer-' . $n] + $newer, $chunk));
    }

    expect(app(OrderPay::class)->giftCard($order->identifier, $card['code'])['error_code'])->toBe(OrderPay::IN_PROGRESS)
        ->and(app(OrderPay::class)->other('gate_bank', ['order' => $order->identifier])['error_code'])->toBe(OrderPay::IN_PROGRESS)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(1000);
});

it('takes no card money when an earlier payment is submitted between the check and the lock', function (string $link, bool $locked, bool $updated) {
    avoucherShopVersion($updated);
    avoucherKernelRead($locked);
    $card = avoucherCard(5000);
    $order = avoucherPlaced('giftcard');
    $attempt = avoucherAttempt($order, 'awaiting_customer');
    avoucherRedeemer()->apply($card['code']);
    avoucherBeforeLock(fn () => DB::table('afina_payments')->where('uuid', $attempt)->update(['pending_stage' => 'processing']));

    // The order's own method pays through the sCommerce pay link, which never asks aVoucher's link.
    $result = $link === 'own link' ? app(OrderPay::class)->giftCard($order->identifier, null) : app(sCheckout::class)->payOrder('giftcard', ['order' => $order->identifier]);

    expect($result)->toMatchArray(['success' => false, 'error_code' => OrderPay::IN_PROGRESS] + ($link === 'own link' ? ['code' => 409] : []))
        ->and(DB::table('afina_payments')->where('uuid', $attempt)->value('pending_stage'))->toBe('processing')
        ->and(avoucherPaidRows($order))->toBe([])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
        // The card is free for another order.
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);
})->with(['own link', 'sCommerce pay link'])->with('kernel read')->with('shop');

it('debits for a card only what no money on its way brings, and nothing while a part of it is unknown', function (Closure $meanwhile, array $outcomes, bool $locked) {
    avoucherShopVersion(true);
    avoucherKernelRead($locked);
    $card = avoucherCard(9000);
    $order = avoucherPlaced('gate_card');
    $meanwhile($order);
    // Before aFina's locked read: a capture the ledger does not show and an unclear payment were not seen.
    [$paid, $balance] = $outcomes[$locked ? 0 : 1];

    $result = app(OrderPay::class)->giftCard($order->identifier, $card['code']);

    expect($paid === null ? array_intersect_key($result, array_flip(['success', 'error_code', 'code'])) : $result['giftcard']['paid'])
        ->toBe($paid ?? ['success' => false, 'error_code' => OrderPay::IN_PROGRESS, 'code' => 409])
        ->and(avoucherPaidRows($order))->toBe($paid === null ? [] : [['giftcard-live', $paid]])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe($balance)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0)
        ->and(app(PayableOrders::class)->lockedRead())->toBe($locked);
})->with([
    'a submitted part' => [fn (FakeOrder $o) => avoucherAttempt($o, 'processing', 3000), [['50.00', 4000], [null, 9000]]],
    'a part captured, not in the ledger yet' => [fn (FakeOrder $o) => avoucherUnrecordedCapture($o, 3000), [['50.00', 4000], ['80.00', 1000]]],
    'all captured, not in the ledger yet' => [fn (FakeOrder $o) => avoucherUnrecordedCapture($o, 8000), [[null, 9000], ['80.00', 1000]]],
    'a create without an answer' => [fn (FakeOrder $o) => avoucherAttempt($o, null, status: 'created'), [[null, 9000], ['80.00', 1000]]],
    'pending from before stages' => [fn (FakeOrder $o) => avoucherAttempt($o, null), [[null, 9000], ['80.00', 1000]]],
    'submitted in another currency' => [fn (FakeOrder $o) => avoucherAttempt($o, 'processing', 3000, 'USD'), [[null, 9000], [null, 9000]]],
])->with('kernel read');

it('pays with one card after another without counting the first as money on its way', function (bool $locked, bool $updated) {
    avoucherShopVersion($updated);
    avoucherKernelRead($locked);
    $cards = [avoucherCard(2000), avoucherCard(5000)];
    $order = avoucherPlaced('giftcard');
    array_map(fn (array $card) => avoucherRedeemer()->apply($card['code']), $cards);

    $result = app(OrderPay::class)->giftCard($order->identifier, null);

    expect($result['giftcard']['paid'])->toBe('70.00')
        ->and(avoucherPaidRows($order))->toBe([['giftcard-live', '20.00'], ['giftcard-live', '50.00']]);
})->with('kernel read')->with('shop');

it('changes no method while a capture is not in the ledger yet or a payment is unclear', function (Closure $meanwhile) {
    avoucherShopVersion(true);
    avoucherKernelRead(true);
    $order = avoucherPlaced('gate_card');
    $meanwhile($order);

    expect(app(OrderPay::class)->other('gate_bank', ['order' => $order->identifier]))->toMatchArray(['success' => false, 'error_code' => OrderPay::IN_PROGRESS, 'code' => 409])
        ->and(GatewayMethod::$asked)->toBe([])
        ->and(avoucherSavedMethod($order))->toBe('gate_card');
})->with([
    'a part captured' => [fn (FakeOrder $o) => avoucherUnrecordedCapture($o, 3000)],
    'a create without an answer' => [fn (FakeOrder $o) => avoucherAttempt($o, null, status: 'created')],
]);

it('keeps the older check while aFina cannot tell which captures the sCommerce ledger shows', function () {
    avoucherShopVersion(true);
    avoucherKernelRead(true);
    // aFina's sCommerce bridge off: no capture records for the sCommerce source.
    $sources = new Elcreator\aFina\Commerce\OrderSources();
    Illuminate\Container\Container::getInstance()->instance(Elcreator\aFina\Commerce\OrderSources::class, $sources);
    Illuminate\Container\Container::getInstance()->instance(PaymentQueries::class, new PaymentQueries(sources: $sources));
    $cards = [avoucherCard(2000), avoucherCard(5000)];
    $order = avoucherPlaced('giftcard');
    array_map(fn (array $card) => avoucherRedeemer()->apply($card['code']), $cards);

    expect(app(OrderPay::class)->giftCard($order->identifier, null)['giftcard']['paid'])->toBe('70.00')
        ->and(app(PayableOrders::class)->lockedRead())->toBeFalse()
        ->and(app(OrderPay::class)->other('gate_bank', ['order' => $order->identifier])['success'])->toBeTrue();
});

it('takes nothing and changes no method when aFina cannot lock the money of the order', function () {
    avoucherShopVersion(true);
    avoucherKernelRead(true);
    $card = avoucherCard(9000);
    $order = avoucherPlaced('gate_card');
    Schema::drop('afina_order_money');

    expect(app(OrderPay::class)->other('gate_bank', ['order' => $order->identifier]))->toMatchArray(['success' => false, 'error_code' => OrderPay::FAILED])
        ->and(avoucherSavedMethod($order))->toBe('gate_card')
        ->and(app(OrderPay::class)->giftCard($order->identifier, $card['code'])['error_code'])->toBe(GiftCardCheckout::FAILED)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(9000);
});

it('refuses a gift card on sCommerce 1.4.2 while another payment of the order is pending, and takes it once that ended', function (string $link, bool $locked) {
    avoucherShopVersion(false);
    avoucherKernelRead($locked);
    $card = avoucherCard(5000);
    $order = avoucherPlaced('gate_card');
    $attempt = avoucherAttempt($order, 'processing', 3000);
    $pay = fn (): array => $link === 'own link' ? app(OrderPay::class)->giftCard($order->identifier, $card['code'])
        : app(sCheckout::class)->payOrder('giftcard', ['order' => $order->identifier, 'giftcard_code' => $card['code']]);

    // A second try is refused the same way: nothing is left behind by the first one.
    foreach ([$pay(), $pay()] as $refused) {
        expect($refused)->toMatchArray(['success' => false, 'error_code' => OrderPay::IN_PROGRESS,
            'message' => 'Another payment for this order is still being processed. Try your gift card again when it has finished.'] + ($link === 'own link' ? ['code' => 409] : []))
            ->and(avoucherPaidRows($order))->toBe([])
            ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(5000)
            ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0)
            ->and($_SESSION['aVoucher']['giftcards'] ?? [])->toBe([]);
    }

    DB::table('afina_payments')->where('uuid', $attempt)->update(['status' => 'failed', 'pending_stage' => null]);

    expect($pay()['giftcard']['paid'])->toBe('50.00')
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(0);
})->with(['own link', 'sCommerce pay link'])->with('kernel read');

it('frees the cards held in the session when another payment of the order is pending', function (bool $locked, bool $updated) {
    avoucherShopVersion($updated);
    avoucherKernelRead($locked);
    $card = avoucherCard(9000);
    $order = avoucherPlaced('giftcard');
    avoucherAttempt($order, 'processing');
    avoucherRedeemer()->apply($card['code']);

    expect(avoucherCardRow($card['id'])->held_minor)->toBeGreaterThan(0)
        ->and(app(OrderPay::class)->giftCard($order->identifier, null))->toMatchArray(['error_code' => OrderPay::IN_PROGRESS, 'code' => 409])
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0)
        ->and($_SESSION['aVoucher']['giftcards'] ?? [])->toBe([]);
})->with('kernel read')->with('shop');

it('takes no part of an order by gift card on sCommerce 1.4.2 beside money on its way or unknown, but leaves an opened page alone', function (Closure $meanwhile, array $paid, bool $locked) {
    avoucherShopVersion(false);
    avoucherKernelRead($locked);
    $card = avoucherCard(9000);
    $order = avoucherPlaced('gate_card');
    $meanwhile($order);
    $paid = $paid[$locked ? 0 : 1];

    $result = app(OrderPay::class)->giftCard($order->identifier, $card['code']);

    expect($result['giftcard']['paid'] ?? $result['error_code'])->toBe($paid ?? OrderPay::IN_PROGRESS)
        ->and(avoucherPaidRows($order))->toBe($paid === null ? [] : [['giftcard-live', $paid]])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe($paid === null ? 9000 : 1000)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);
})->with([
    'a submitted part' => [fn (FakeOrder $o) => avoucherAttempt($o, 'processing', 3000), [null, null]],
    'submitted in another currency' => [fn (FakeOrder $o) => avoucherAttempt($o, 'processing', 3000, 'USD'), [null, null]],
    // Before aFina's locked read these were not seen.
    'a part captured, not in the ledger yet' => [fn (FakeOrder $o) => avoucherUnrecordedCapture($o, 3000), [null, '80.00']],
    'a create without an answer' => [fn (FakeOrder $o) => avoucherAttempt($o, null, status: 'created'), [null, '80.00']],
    'a page only opened' => [fn (FakeOrder $o) => avoucherAttempt($o, 'awaiting_customer'), ['80.00', '80.00']],
])->with('kernel read');

it('refuses a gift card on sCommerce 1.4.2 while the shop ledger shows a pending payment, until staff cancel it', function (float $pending) {
    avoucherShopVersion(false);
    $card = avoucherCard(9000);
    $order = avoucherPlaced('gate_card');
    (new PaymentFlow())->record($order, new LedgerEntry('final', 'pending', $pending, 'EUR', 'mock-live', 'pi_1'));
    avoucherRedeemer()->apply($card['code']);

    expect(app(OrderPay::class)->giftCard($order->identifier, null))->toMatchArray(['error_code' => OrderPay::IN_PROGRESS, 'code' => 409,
        'message' => 'Another payment for this order is still being processed. Try your gift card again when it has finished.'])
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe(9000)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);

    DB::table('s_order_payments')->where('provider_ref', 'pi_1')->update(['status' => 'canceled']);

    expect(app(OrderPay::class)->giftCard($order->identifier, $card['code'])['giftcard']['paid'])->toBe('80.00');
})->with(['all of it' => [80.0], 'a part of it' => [30.0]]);

it('still opens another method on sCommerce 1.4.2 while a payment is pending', function () {
    avoucherShopVersion(false);
    $order = avoucherPlaced('gate_card');
    avoucherAttempt($order, 'processing');

    expect(app(OrderPay::class)->other('gate_bank', ['order' => $order->identifier])['success'])->toBeTrue();
});

it('debits only what no other payment reserved between the request and the lock', function (bool $updated, string $status, float $reserved, array $paid, int $balance) {
    avoucherShopVersion($updated);
    $card = avoucherCard(9000);
    $order = avoucherPlaced('giftcard');
    avoucherRedeemer()->apply($card['code']);
    avoucherBeforeLock(fn () => (new PaymentFlow())->record($order, new LedgerEntry('final', $status, $reserved, 'EUR', 'mock-live', 'pi_1')));

    $result = app(GiftCardCheckout::class)->pay(['identifier' => $order->identifier]);

    expect($paid === [] ? $result['error_code'] : $result['giftcard']['paid'])->toBe($paid === [] ? OrderPay::IN_PROGRESS : $paid[0][1])
        ->and(avoucherPaidRows($order))->toBe($paid)
        ->and(avoucherCardRow($card['id'])->balance_minor)->toBe($balance)
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);
})->with('shop')->with([
    'all authorized' => ['authorized', 80.0, [], 9000],
    'all pending' => ['pending', 80.0, [], 9000],
    'a part authorized' => ['authorized', 50.0, [['giftcard-live', '30.00']], 6000],
]);

it('stops at the next card when an earlier payment is submitted after the first one was debited', function (bool $updated) {
    avoucherShopVersion($updated);
    $cards = [avoucherCard(2000), avoucherCard(5000)];
    $order = avoucherPlaced('giftcard');
    $attempt = avoucherAttempt($order, 'awaiting_customer');
    array_map(fn (array $card) => avoucherRedeemer()->apply($card['code']), $cards);
    DB::listen(function ($query) use ($attempt): void {
        if (str_starts_with($query->sql, 'insert into "s_order_payments"')) {
            DB::table('afina_payments')->where('uuid', $attempt)->update(['pending_stage' => 'processing']);
        }
    });

    $result = app(OrderPay::class)->giftCard($order->identifier, null);

    expect($result['success'])->toBeTrue()
        ->and($result['giftcard']['paid'])->toBe('20.00')
        ->and(avoucherPaidRows($order))->toBe([['giftcard-live', '20.00']])
        ->and(avoucherCardRow($cards[1]['id'])->balance_minor)->toBe(5000)
        ->and(avoucherCardRow($cards[1]['id'])->held_minor)->toBe(0);
})->with('shop');

it('collects nothing twice while another method has the money reserved', function () {
    avoucherShopVersion(true);
    $order = avoucherPlaced('gate_card');
    (new PaymentFlow())->record($order, new LedgerEntry('final', 'authorized', 80.0, 'EUR', 'mock-live', 'pi_1'));

    expect(app(OrderPay::class)->other('gate_bank', ['order' => $order->identifier])['success'])->toBeFalse()
        ->and(app(OrderPay::class)->giftCard($order->identifier, avoucherCard(5000)['code'])['error_code'])->toBe(GiftCardCheckout::NOTHING_DUE)
        ->and(avoucherSavedMethod($order))->toBe('gate_card');
});

it('changes the method under the order lock and calls the method after the commit', function () {
    avoucherShopVersion(true);
    $order = avoucherPlaced('giftcard');
    $levels = [];
    DB::listen(function ($query) use (&$levels) {
        if (preg_match('/^(select|update)\b.*"s_orders"/', $query->sql, $m)) {
            $levels[] = [$m[1], DB::transactionLevel()];
        }
    });

    app(OrderPay::class)->other('gate_card', ['order' => $order->identifier]);

    // Found, then locked and changed in one transaction, then read by sCommerce outside it; the end of the attempt is locked too.
    expect($levels)->toBe([['select', 0], ['select', 1], ['update', 1], ['select', 0], ['select', 1], ['update', 1]]);
});

it('posts the code to aVoucher only where the sCommerce pay link would drop it', function (bool $updated) {
    avoucherShopVersion($updated);

    expect((new GiftCardPaymentMethod(''))->payButton(avoucherPlaced()->identifier))
        ->toContain('action="https://shop.example.test/' . ($updated ? 'avoucher/order/giftcard' : 'sCommerce.payOrder/giftcard') . '"');
})->with('shop');

it('answers scripts with JSON and forms with a redirect and a one-time message', function () {
    avoucherShopVersion(true);
    $controller = app(OrderPayController::class);
    $order = avoucherPlaced('giftcard');
    $fields = ['order' => $order->identifier, 'payment_method' => 'gate_card'];

    $json = $controller->other(avoucherPayRequest($fields));
    $missing = $controller->giftCard(avoucherPayRequest(['order' => 'none', 'giftcard_code' => 'X']));
    $form = $controller->other(avoucherPayRequest($fields, []));
    $refused = $controller->other(avoucherPayRequest(['payment_method' => 'gate_off'] + $fields, ['HTTP_REFERER' => 'https://shop.example.test/pay?order=1']));

    expect($json->getStatusCode())->toBe(200)
        ->and(json_decode($json->getContent(), true)['redirectTo'])->toBe('https://pay.example.test/session')
        ->and($missing->getStatusCode())->toBe(404)
        ->and([$form->getStatusCode(), $form->headers->get('Location')])->toBe([303, 'https://pay.example.test/session'])
        ->and([$refused->getStatusCode(), $refused->headers->get('Location')])->toBe([303, 'https://shop.example.test/pay?order=1'])
        ->and(app(OrderPaySnippet::class)(['order' => $order->identifier]))->toContain('This payment method cannot be used for this order.')
        ->and(app(OrderPaySnippet::class)(['order' => $order->identifier]))->not->toContain('cannot be used');
});

it('takes no gift card for a placed order while the method is off', function (string $how) {
    avoucherShopVersion(true);
    $card = avoucherCard(5000);
    $order = avoucherPlaced('gate_card');

    if ($how === 'row') {
        sPaymentMethod::query()->where('name', 'giftcard')->update(['active' => false]);
    } else {
        $this->app['config']->set('cms.settings.aVoucher.redeem.enabled', false);
        $this->app->forgetInstance(Elcreator\aVoucher\Redemption\RedeemSettings::class);
        $this->app->forgetInstance(Elcreator\aVoucher\Redemption\GiftCardRedeemer::class);
    }

    expect(app(OrderPay::class)->giftCard($order->identifier, $card['code'])['error_code'])->toBe(OrderPay::METHOD_UNAVAILABLE)
        ->and(app(OrderPaySnippet::class)(['order' => $order->identifier]))->not->toContain('giftcard_code')->toContain('value="gate_card"')
        ->and(avoucherCardRow($card['id'])->held_minor)->toBe(0);
})->with(['setting' => ['setting'], 'inactive method row' => ['row']]);

it('is a 404 without the sCommerce bridge', function () {
    expect(app(OrderPayController::class)->other(avoucherPayRequest(['order' => 'x', 'payment_method' => 'gate_card']))->getStatusCode())->toBe(404)
        ->and(app(OrderPaySnippet::class)(['order' => 'x']))->toBe('');
});

it('shows the gift card form and the methods that can take the rest', function (bool $updated) {
    avoucherShopVersion($updated);
    $order = avoucherPlaced('giftcard');
    $keys = static fn (string $html): array => preg_match_all('/name="payment_method" value="([^"]+)"/', $html, $m) ? $m[1] : [];

    $whole = app(OrderPaySnippet::class)(['order' => $order->identifier]);
    app(OrderPay::class)->giftCard($order->identifier, avoucherCard(5000)['code']);
    $rest = app(OrderPaySnippet::class)(['order' => $order->identifier]);

    expect($keys($whole))->toBe(['gate_card', 'gate_bank', 'whole'])
        ->and($keys($rest))->toBe(['gate_card', 'gate_bank'])
        ->and($rest)->toContain('Still to pay: 30.00 EUR')->toContain('name="giftcard_code"')->toContain('Pay 30.00 EUR with Gate_card')
        ->toContain('action="https://shop.example.test/avoucher/order/pay"')
        ->and(app(OrderPaySnippet::class)(['order' => 'unknown']))->toBe('');
})->with('shop');

it('checks the CSRF token of the pay links as the sCommerce pay link does', function () {
    $routes = file_get_contents(avoucherPath('routes/web.php'));

    expect($routes)->toContain("class_exists(\$csrf) ? ['web', \$csrf] : ['web']")
        ->toContain('VerifyStorefrontCsrfToken');
});
