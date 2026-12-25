<?php

use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityLevel;
use Elcreator\aFina\Capabilities\CapabilityQuery;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Capabilities\KernelCapabilities;
use Elcreator\aFina\Capabilities\Testing\EvidenceCheck;
use Elcreator\aFina\Capabilities\TransactionType;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aVoucher\Accounting\VoucherCapabilities;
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

it('registers nothing in the core but the data subject listener when switched off', function () {
    $app = avoucherBoot(['enabled' => false]);
    $app->instance('events', new Illuminate\Events\Dispatcher($app));
    (new aVoucherServiceProvider($app))->boot();
    $events = $app->make('events');

    expect($app->make(SubscriptionRegistry::class)->handledConsumers())->toBe([])
        ->and($app->make(Elcreator\aFina\Finance\ProviderRegistry::class)->hasInternalSource(aVoucherServiceProvider::PAYMENT_SOURCE))->toBeFalse()
        ->and(AvoucherTestCore::$snippets)->toBe([])
        ->and($events->hasListeners(aVoucherServiceProvider::SUBJECT_DATA))->toBeTrue()
        ->and($events->hasListeners(aVoucherServiceProvider::COLLECT_BYPASS))->toBeFalse()
        ->and($events->hasListeners(Elcreator\aVoucher\SCommerce\GiftCardBridge::CANCELLED))->toBeFalse();
});

it('still erases recipient data through the subject listener when switched off', function () {
    $app = avoucherBoot(['enabled' => false]);
    $app->instance('events', new Illuminate\Events\Dispatcher($app));
    (new aVoucherServiceProvider($app))->boot();
    $card = avoucherCard();
    $app->make(Elcreator\aVoucher\Privacy\RecipientData::class)->store($card['id'], new Elcreator\aVoucher\Privacy\Recipient('Ann', 'ann@example.test', 'Enjoy'));
    $app['config']->set(Elcreator\aFina\Privacy\SharedSubject::SETTING, true);

    $result = (new Elcreator\aFina\Privacy\SharedSubject())->ask('erase', Elcreator\aFina\Privacy\SharedSubject::subject('ann@example.test', null, []), false, ['actor' => 'dpo', 'reason' => 'request']);

    expect($result[0]['erased'])->toBe(1)
        ->and(DB::table('avoucher_recipients')->count())->toBe(0);
});

it('registers consumers, the payment source, snippets and the bypass when enabled', function () {
    $app = avoucherBoot(['enabled' => true]);
    $app->instance('events', new Illuminate\Events\Dispatcher($app));
    (new aVoucherServiceProvider($app))->boot();

    expect($app->make(SubscriptionRegistry::class)->handledConsumers())->toBe([AVOUCHER_LIVE, AVOUCHER_TEST])
        ->and($app->make(Elcreator\aFina\Finance\ProviderRegistry::class)->hasInternalSource(aVoucherServiceProvider::PAYMENT_SOURCE))->toBeTrue()
        ->and(AvoucherTestCore::$snippets)->toHaveKeys(['aVoucherCodes', 'aVoucherPromo', 'aVoucherGiftCard'])
        ->and($app->make('events')->hasListeners(aVoucherServiceProvider::COLLECT_BYPASS))->toBeTrue();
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

it('prefers the bound OrderProviderInterface over a bare aFina sCommerce adapter', function () {
    $app = avoucherBoot();
    $adapter = new AvoucherFakeShop();
    $shop = new AvoucherFakeShop();
    $shop->orders['1001'] = avoucherOrder([avoucherLine('GIFT-25')]);
    $app->instance(OrderSource::SCOMMERCE_ADAPTER, $adapter);
    $app->instance(OrderProviderInterface::class, $shop);

    expect(avoucherDeliver($app, avoucherCapture())->receipt['issued'])->toBe(1)
        ->and($shop->loads)->toBe(1)
        ->and($adapter->loads)->toBe(0);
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
        ->and($subscriber->eventTypes())->toBe(['PaymentCaptured', 'OrderCreated', 'OrderUpdated']);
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

it('loads without aSync or sCommerce; only the bridge namespace uses sCommerce classes', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(avoucherPath('src'), FilesystemIterator::SKIP_DOTS));
    $bridge = str_replace('\\', '/', avoucherPath('src/SCommerce/'));

    foreach ($files as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        $code = (string) file_get_contents($path);

        expect($code)->not->toContain('aSync');

        if (!str_starts_with($path, $bridge)) {
            // Outside the bridge, sCommerce classes appear only as strings of the capability guard.
            expect($code)->not->toMatch('/^use Seiger\\\\/m')
                ->and($code)->not->toMatch('/Seiger\\\\sCommerce\\\\[A-Za-z\\\\]+::/')
                ->and($code)->not->toMatch('/new \\\\?Seiger\\\\/');
        }
    }

    expect(class_exists('Elcreator\aSync\aSyncServiceProvider'))->toBeFalse()
        ->and(class_exists('Seiger\sCommerce\Models\sOrder'))->toBeFalse()
        ->and(json_decode(file_get_contents(avoucherPath('composer.json')), true)['require'])->toHaveKey('elcreator/afina')
        ->and(json_decode(file_get_contents(avoucherPath('composer.json')), true)['suggest'])->toHaveKey('seiger/scommerce');
});

it('boots on a bare container without sCommerce and loads no class of the bridge', function () {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(avoucherPath('tests/Support/no-scommerce.php')) . ' 2>&1', $out, $code);

    expect($code)->toBe(0)
        ->and(json_decode(implode("\n", $out), true))->toBe(['declared' => [], 'supported' => false, 'promo' => false, 'snippets' => ['aVoucherCodes', 'aVoucherPromo', 'aVoucherOrderPay', 'aVoucherGiftCard']]);
});

it('wires the gift card and promo bridges only on PHP 8.4 with sCommerce present', function () {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(avoucherPath('tests/Support/with-scommerce.php')) . ' 2>&1', $out, $code);
    $php84 = PHP_VERSION_ID >= 80400;

    expect($code)->toBe(0)
        ->and(json_decode(implode("\n", $out), true))->toBe(['supported' => $php84, 'wired' => $php84, 'listens' => $php84, 'promo' => $php84, 'promoListens' => $php84, 'sources' => ['giftcard']]);
});

it('does not wire the gift card payment without aFina Finance, so no card is paid without its Finance fact', function () {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(avoucherPath('tests/Support/with-scommerce.php')) . ' no-finance 2>&1', $out, $code);
    $php84 = PHP_VERSION_ID >= 80400;

    expect($code)->toBe(0)
        ->and(json_decode(implode("\n", $out), true))->toBe(['supported' => $php84, 'wired' => false, 'listens' => $php84, 'promo' => $php84, 'promoListens' => $php84, 'sources' => []]);
});

it('reserves the giftcard internal payment source on the Finance registry, also when it is resolved later', function () {
    $early = avoucherBoot([], false);
    $early->make(Elcreator\aFina\Finance\ProviderRegistry::class);
    (new aVoucherServiceProvider($early))->register();
    $late = avoucherBoot();

    expect($early->make(Elcreator\aFina\Finance\ProviderRegistry::class)->internalSources())->toBe(['giftcard'])
        ->and($late->resolved(Elcreator\aFina\Finance\ProviderRegistry::class))->toBeFalse()
        ->and($late->make(Elcreator\aFina\Finance\ProviderRegistry::class)->internalSources())->toBe(['giftcard']);
});

/** aFina's capability registry with the kernel's own lines, as aFinaServiceProvider binds it. */
function avoucherCapabilities(Illuminate\Container\Container $app): CapabilityRegistry
{
    $app->singleton(CapabilityRegistry::class, static function () {
        $registry = new CapabilityRegistry();
        // An aFina before 0.1.85 registers its lines like any package's.
        $register = method_exists($registry, 'registerKernel') ? 'registerKernel' : 'register';
        $registry->$register(KernelCapabilities::PROVIDER, KernelCapabilities::declaration(...));

        return $registry;
    });

    return $app->make(CapabilityRegistry::class);
}

/** @return array<string, list<string>> who answers for the site, by area */
function avoucherSiteAnswers(CapabilityRegistry $registry): array
{
    $out = [];

    foreach ($registry->siteOverview() as $answer) {
        $out[$answer->query->area->value][] = $answer->provider;
    }

    return $out;
}

it('answers for vouchers in place of the kernel, with evidence and the manual route for unknown cards', function () {
    $registry = avoucherCapabilities(avoucherBoot());
    $answer = $registry->declared('avoucher', new CapabilityQuery(CapabilityArea::VOUCHER, TransactionType::ANY));
    $kernel = avoucherSiteAnswers(avoucherCapabilities(avoucherBoot(['enabled' => false])));

    expect($answer->level)->toBe(CapabilityLevel::ASSISTED)
        ->and($answer->manualRoute)->toContain('tab Gift cards')->toContain('avoucher.treatment.propose')
        ->and($registry->error('avoucher'))->toBeNull()
        ->and(EvidenceCheck::missing(VoucherCapabilities::declaration(), dirname(__DIR__, 2)))->toBe([])
        // Only the voucher area changes hands; switched off, the kernel's own line stays.
        ->and($kernel['voucher'])->toBe(['afina'])
        ->and(avoucherSiteAnswers($registry))->toBe([...$kernel, 'voucher' => ['avoucher']]);
})->skip(!method_exists(CapabilityRegistry::class, 'registerPackage'), 'needs aFina 0.1.85');

it('declares its capabilities also on a registry resolved before the provider registers', function () {
    $app = avoucherBoot([], false);
    $registry = avoucherCapabilities($app);
    (new aVoucherServiceProvider($app))->register();

    expect(avoucherSiteAnswers($registry)['voucher'])->toBe(['avoucher']);
})->skip(!method_exists(CapabilityRegistry::class, 'registerPackage'), 'needs aFina 0.1.85');

it('registers on an aFina that knows no packages without a connection, and declares nothing there', function () {
    expect(avoucherCapabilities(avoucherBoot())->declaration('avoucher'))->toBeNull();
})->skip(method_exists(CapabilityRegistry::class, 'registerPackage'), 'needs an aFina before 0.1.85');

it('passes only the source, id, payment status and environment of an order event', function () {
    $app = avoucherBoot();
    $app->make(SubscriptionRegistry::class);
    $order = avoucherOrder([avoucherLine('GIFT-25')], contact: ['email' => 'buyer@example.test', 'phone' => '+421900000000']);

    $payload = avoucherView($app, avoucherIngested($order))->payload;
    // Pruned objects and lists stay as empty shells; nothing of their content remains.
    $kept = array_filter($payload, static function ($v): bool {
        $data = json_decode((string) json_encode($v), true);
        $leaves = 0;
        is_array($data) ? array_walk_recursive($data, static function () use (&$leaves) {
            $leaves++;
        }) : $leaves++;

        return $leaves > 0;
    });

    expect(array_keys($kept))->toEqualCanonicalizing(['source', 'local_id', 'payment_status', 'environment'])
        ->and(json_encode($payload))->not->toContain('buyer@example.test')->not->toContain('GIFT-25');
});

it('fails MINIMISATION_POLICY_MISSING on an order event when the operator policy drops the payment status', function () {
    $app = avoucherBoot();
    $app['config']->set(AVOUCHER_RECIPIENTS, [AVOUCHER_LIVE => ['mode' => 'allowlist', 'allow' => ['/ledger_kind', '/environment', '/allocations/*/order_local_id'], 'mask' => []]]);
    avoucherShop($app, avoucherOrder([avoucherLine('GIFT-25')]));

    $e = avoucherCaught(fn () => avoucherDeliver($app, avoucherIngested(avoucherOrder([avoucherLine('GIFT-25')]))));

    expect($e)->toBeInstanceOf(PermanentIntegrationException::class)
        ->and($e->getMessage())->toStartWith('MINIMISATION_POLICY_MISSING:');
});
