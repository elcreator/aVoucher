<?php

use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aVoucher\aVoucherServiceProvider;
use Elcreator\aVoucher\Delivery\EvoMailer;
use Elcreator\aVoucher\GiftCards\GiftCardSubscriber;
use Elcreator\aVoucher\Orders\OrderSource;
use Illuminate\Support\Facades\DB;

it('registers a live and a test consumer with the allowlist minimisation policy', function () {
    $app = avoucherBoot();
    $registry = $app->make(SubscriptionRegistry::class);

    expect($registry->handledConsumers())->toBe([AVOUCHER_LIVE, AVOUCHER_TEST])
        ->and($registry->environment(AVOUCHER_LIVE))->toBe('live')
        ->and($registry->environment(AVOUCHER_TEST))->toBe('test')
        ->and($app['config']->get(AVOUCHER_RECIPIENTS))->toBe([AVOUCHER_LIVE => GiftCardSubscriber::MINIMISATION, AVOUCHER_TEST => GiftCardSubscriber::MINIMISATION])
        ->and(GiftCardSubscriber::MINIMISATION['mode'])->toBe('allowlist');
});

it('passes only the order link, ledger kind and environment through its policy', function () {
    $app = avoucherBoot();
    $app->make(SubscriptionRegistry::class);

    $payload = avoucherView($app, avoucherCapture())->payload;

    // The kernel keeps a pruned object as an empty one; nothing of it remains.
    expect(array_keys(array_filter($payload, static fn ($v) => $v !== [])))->toEqualCanonicalizing(['allocations', 'ledger_kind', 'environment'])
        ->and(array_keys($payload['allocations'][0]))->toEqualCanonicalizing(['commerce_source', 'order_local_id']);
});

it('keeps an operator-configured policy for the same consumer', function () {
    $app = avoucherBoot();
    $custom = ['mode' => 'allowlist', 'allow' => ['/ledger_kind', '/environment', '/allocations/*/order_local_id'], 'mask' => []];
    $app['config']->set(AVOUCHER_RECIPIENTS, [AVOUCHER_LIVE => $custom]);

    $app->make(SubscriptionRegistry::class);

    expect($app['config']->get(AVOUCHER_RECIPIENTS)[AVOUCHER_LIVE])->toBe($custom);
});

it('does not touch the database or the secret while the provider registers', function () {
    $app = avoucherBoot([], false);
    $queries = 0;
    $app['db']->connection()->listen(function () use (&$queries) {
        $queries++;
    });
    $app->singleton(Elcreator\aFina\Security\Crypt::class, static fn () => throw new RuntimeException('The secret was read.'));

    (new aVoucherServiceProvider($app))->register();
    $app->make(SubscriptionRegistry::class);

    expect($queries)->toBe(0);
});

it('registers nothing when switched off', function () {
    $app = avoucherBoot(['enable' => false]);

    expect($app->make(SubscriptionRegistry::class)->handledConsumers())->toBe([]);
});

it('fails ORDER_SOURCE_MISSING permanently, without a fatal, when no order source is bound', function () {
    $app = avoucherBoot();

    $e = avoucherCaught(fn () => avoucherDeliver($app, avoucherCapture()));

    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith('ORDER_SOURCE_MISSING:')
        ->and($e->getMessage())->toContain('such as sCommerce, then redeliver')
        ->and($e->remedy)->toBe('aVoucher::global.error_order_source_missing')
        ->and($e)->not->toBeInstanceOf(Illuminate\Contracts\Container\BindingResolutionException::class)
        ->and(DB::table('avoucher_codes')->count())->toBe(0)
        ->and($app->make(OrderSource::class)->available())->toBeFalse()
        // Storefront pages still render.
        ->and($app->make(Elcreator\aVoucher\Storefront\CodesSnippet::class)([]))->toBe('');
});

it('uses the bound aFina sCommerce adapter when no provider interface is bound', function () {
    $app = avoucherBoot();
    $shop = new AvoucherFakeShop();
    $shop->orders['1001'] = avoucherOrder([avoucherLine('GIFT-25')]);
    $app->instance(OrderSource::SCOMMERCE_ADAPTER, $shop);

    expect(avoucherDeliver($app, avoucherCapture())->receipt['issued'])->toBe(1)
        ->and($shop->loads)->toBe(1);
});

it('skips without loading the order while no gift card SKU is configured', function () {
    $app = avoucherBoot(['gift_cards.skus' => []]);
    $shop = avoucherShop($app, avoucherOrder([avoucherLine('GIFT-25')]));

    expect(avoucherDeliver($app, avoucherCapture())->receipt)->toBe(['skipped' => 'no_gift_card_skus'])
        ->and($shop->loads)->toBe(0);
});

it('ignores its own events and other event types', function () {
    $app = avoucherBoot();
    $subscriber = avoucherSubscriber($app);
    $capture = avoucherCapture();
    $other = new Elcreator\aFina\Events\IntegrationEvent($capture->event_id, 'OrderChanged', 1, 'afina', 'order', '1001', null,
        $capture->occurred_at, $capture->recorded_at, $capture->correlation_id, null, ['environment' => 'live']);

    expect($subscriber->handle($other)->receipt)->toBe(['skipped' => 'not_handled'])
        ->and($subscriber->eventTypes())->toBe(['PaymentCaptured']);
});

it('boots: snippet, views, translations and a route when a router exists', function () {
    $app = avoucherBoot();
    (new aVoucherServiceProvider($app))->boot();

    expect(AvoucherTestCore::$snippets)->toHaveKey('aVoucherCodes')
        ->and((AvoucherTestCore::$snippets['aVoucherCodes'])([]))->toBe('');
});

it('renders nothing instead of failing the page when the snippet breaks', function () {
    $app = avoucherBoot();
    (new aVoucherServiceProvider($app))->boot();
    // No aFina secret configured: the code engine cannot be built.
    $app->singleton(Elcreator\aFina\Security\Crypt::class, static fn () => throw new Elcreator\aFina\Security\CryptException('No encryption key is configured.'));
    $_SESSION['orderNumber'] = 1001;

    expect((AvoucherTestCore::$snippets['aVoucherCodes'])([]))->toBe('');
});

it('sends mail through evo()->sendmail without the Event Log entry, and reports a refusal', function () {
    avoucherBoot();
    $mailer = new EvoMailer();

    $mailer->send('buyer@example.test', 'Subject', '<p>Body</p>');
    AvoucherTestCore::$mailResult = false;

    expect(AvoucherTestCore::$mails[0])->toBe(['to' => 'buyer@example.test', 'subject' => 'Subject', 'body' => '<p>Body</p>', 'logged' => false])
        ->and(Elcreator\aVoucher\Delivery\EvoMailLogGuard::logging())->toBeTrue()
        ->and(fn () => $mailer->send('buyer@example.test', 'Subject', 'Body'))->toThrow(RuntimeException::class)
        ->and(Elcreator\aVoucher\Delivery\EvoMailLogGuard::logging())->toBeTrue();
});

it('loads without aSync or sCommerce and references neither', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(avoucherPath('src'), FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        $code = (string) file_get_contents($file->getPathname());

        expect($code)->not->toContain('aSync')
            ->and($code)->not->toContain('Seiger\\');
    }

    expect(class_exists('Elcreator\aSync\aSyncServiceProvider'))->toBeFalse()
        ->and(class_exists('Seiger\sCommerce\Models\sOrder'))->toBeFalse()
        ->and(json_decode(file_get_contents(avoucherPath('composer.json')), true)['require'])->toHaveKey('elcreator/afina')
        ->and(json_decode(file_get_contents(avoucherPath('composer.json')), true)['suggest'])->toHaveKey('seiger/scommerce');
});
