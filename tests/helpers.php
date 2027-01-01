<?php

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aVoucher\aVoucherServiceProvider;
use Elcreator\aVoucher\Delivery\MailerInterface;
use Elcreator\aVoucher\GiftCards\GiftCardSubscriber;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\View\Factory as ViewFactoryContract;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Engines\PhpEngine;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;

/** Shared setup for the suite. Helpers are prefixed `avoucher`. */

const AVOUCHER_LIVE = 'avoucher/live/giftcards.v1';
const AVOUCHER_TEST = 'avoucher/test/giftcards.v1';
const AVOUCHER_RECIPIENTS = 'cms.settings.aFina.minimisation.recipients';

function avoucherPath(string $relative = ''): string
{
    return dirname(__DIR__) . ($relative === '' ? '' : '/' . ltrim($relative, '/'));
}

/**
 * A fresh container with in-memory SQLite built by the real migrations, Blade and the English
 * messages, and the aVoucher provider registered (not booted) on top.
 *
 * @param array<string, mixed> $config overrides of `cms.settings.aVoucher`
 * @param string $prefix table prefix, as Evolution CMS sites usually have one
 */
function avoucherBoot(array $config = [], bool $register = true, string $prefix = ''): Container
{
    $container = new AvoucherTestContainer();
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => $prefix]);
    $capsule->setEventDispatcher(new Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));

    AvoucherTestCore::$config = ['site_name' => 'Demo Shop', 'site_url' => 'https://shop.example.test/'];
    AvoucherTestCore::$snippets = [];
    AvoucherTestCore::$mails = [];
    AvoucherTestCore::$mailResult = true;
    AvoucherTestCore::$webUser = 0;
    AvoucherTestCore::$manager = 0;
    AvoucherTestCore::$permissions = [];
    $_SESSION = [];

    $files = glob(AVOUCHER_AFINA_PATH . '/database/migrations/*.php') ?: [];
    sort($files);
    $own = glob(avoucherPath('database/migrations/*.php')) ?: [];
    sort($own);
    // Each require of a migration declares a new anonymous class that is never freed: load each once.
    static $migrations = [];

    foreach ([...$files, ...$own] as $file) {
        ($migrations[$file] ??= require $file)->up();
    }

    $fs = new Filesystem();
    $loader = new FileLoader($fs, avoucherPath('lang'));
    $loader->addNamespace('aVoucher', avoucherPath('lang'));
    $container->instance('translator', new Translator($loader, 'en'));

    $resolver = new EngineResolver();
    $blade = new BladeCompiler($fs, AVOUCHER_TEST_ROOT . '/storage/blade');
    $resolver->register('blade', static fn () => new CompilerEngine($blade, $fs));
    $resolver->register('php', static fn () => new PhpEngine($fs));
    $views = new Factory($resolver, new FileViewFinder($fs, [AVOUCHER_TEST_ROOT . '/views']), new Dispatcher($container));
    $views->setContainer($container);
    $views->addNamespace('aVoucher', avoucherPath('views'));
    $container->instance(ViewFactoryContract::class, $views);
    $container->instance('view', $views);

    $container->singleton(Crypt::class, static fn () => new Crypt(Crypt::generateKey()));
    $container->singleton(SubscriptionRegistry::class);
    $container->instance(MailerInterface::class, new AvoucherFakeMailer());
    // aFina Finance as FinanceServiceProvider binds it, with the outbox on the test database.
    $container->singleton(ProviderRegistry::class);
    $container->singleton(EventPublisher::class, static fn ($app) => new OutboxPublisher($app->make(SubscriptionRegistry::class), 'local'));
    $container->singleton(InternalPayments::class);

    // aFina with the locked read binds PaymentQueries to the order sources, where SCommerceBootstrap registers the ledger's captures.
    if (method_exists(Elcreator\aFina\Commerce\OrderSources::class, 'registerCaptureRecords')) {
        $container->singleton(Elcreator\aFina\Commerce\OrderSources::class);
        $container->make(Elcreator\aFina\Commerce\OrderSources::class)->registerCaptureRecords('scommerce', new Elcreator\aFina\SCommerce\Payments\RecordedCaptures());
        $container->singleton(Elcreator\aFina\Finance\Payments\PaymentQueries::class,
            static fn ($app) => new Elcreator\aFina\Finance\Payments\PaymentQueries(sources: $app->make(Elcreator\aFina\Commerce\OrderSources::class)));
    }

    if ($register) {
        // The switch is read while the provider registers.
        if (array_key_exists('enabled', $config)) {
            $container['config']->set('cms.settings.aVoucher.enabled', $config['enabled']);
        }

        (new aVoucherServiceProvider($container))->register();

        foreach (['gift_cards.skus' => ['GIFT-25', 'GIFT-50'], ...$config] as $key => $value) {
            $container['config']->set('cms.settings.aVoucher.' . $key, $value);
        }

        AvoucherVisitor::reset();
        $container->instance(Elcreator\aVoucher\Redemption\CheckoutSession::class, new Elcreator\aVoucher\Redemption\CheckoutSession(
            static fn (): string => AvoucherVisitor::$session,
            static fn (): string => AvoucherVisitor::$ip,
        ));
    }

    return $container;
}

/** The container plus what console commands and the manager module ask of the application. */
final class AvoucherTestContainer extends Container
{
    /** @var list<array{name: string, file: string, hidden: bool}> */
    public array $modules = [];

    public function registerRoutingModule($name, $file, $icon = 'fa fa-cube', $hidden = false)
    {
        $this->modules[] = ['name' => $name, 'file' => $file, 'hidden' => $hidden];

        return md5($name);
    }

    public function runningUnitTests(): bool
    {
        return true;
    }
}

final class AvoucherFakeMailer implements MailerInterface
{
    /** @var list<array{to: string, subject: string, html: string}> */
    public array $sent = [];

    public int $failures = 0;

    public function send(string $to, string $subject, string $html): void
    {
        if ($this->failures > 0) {
            $this->failures--;

            throw new RuntimeException('SMTP is down.');
        }

        $this->sent[] = ['to' => $to, 'subject' => $subject, 'html' => $html];
    }
}

final class AvoucherFakeShop implements OrderProviderInterface
{
    /** @var array<string, OrderSnapshot> */
    public array $orders = [];

    public int $loads = 0;

    public function get(string $localId): OrderSnapshot
    {
        $this->loads++;

        return $this->orders[$localId] ?? throw new NotFoundException("No order {$localId}.");
    }
}

/** Binds a fake shop as the order provider and returns it. */
function avoucherShop(Container $app, OrderSnapshot ...$orders): AvoucherFakeShop
{
    $shop = new AvoucherFakeShop();

    foreach ($orders as $order) {
        $shop->orders[$order->localId] = $order;
    }

    $app->instance(OrderProviderInterface::class, $shop);

    return $shop;
}

function avoucherLine(string $sku, string $quantity = '1', int $unitMinor = 2500, string $currency = 'EUR', bool $requiresShipping = false, int $productId = 10, ?string $key = null): OrderLine
{
    $unit = new Money($unitMinor, $currency);

    return new OrderLine($key ?? $productId . ':0:' . $sku, $productId, 0, $sku, $sku, 'Product ' . $sku, $quantity, $unit,
        $unit->multiply(max(1, (int) $quantity)), $requiresShipping, !$requiresShipping);
}

/**
 * @param list<OrderLine> $lines
 * @param int $paymentStatus the shop's code; sCommerce 3 is paid, 2 partly paid
 */
function avoucherOrder(array $lines, string $id = '1001', string $environment = 'live', array $contact = ['email' => 'buyer@example.test'], ?string $customerId = null, string $currency = 'EUR', int $paymentStatus = 3): OrderSnapshot
{
    $total = array_reduce($lines, static fn (int $sum, OrderLine $l) => $sum + ($l->unitPrice->currency === $currency ? $l->lineTotal->amount_minor : 0), 0);

    return new OrderSnapshot('scommerce', $id, null, 1, $environment, $customerId, $customerId === null ? 'guest_demo' : null, $contact, [],
        1, $paymentStatus, '2026-12-07T10:00:00.000Z', '2026-12-07T10:00:00.000Z', $currency, new Money($total, $currency), $lines, false);
}

/** The order event aFina's OrderIngest publishes for a snapshot (OrderCreated or OrderUpdated). */
function avoucherIngested(OrderSnapshot $order, bool $created = false): IntegrationEvent
{
    return new IntegrationEvent(IntegrationEvent::newId(), $created ? 'OrderCreated' : 'OrderUpdated', 1, 'scommerce', 'order', $order->localId, null,
        '2026-12-07T10:06:00.000Z', '2026-12-07T10:06:00.000Z', IntegrationEvent::newId(), null, $order->toArray());
}

function avoucherCapture(string $orderId = '1001', string $environment = 'live', string $kind = 'final'): IntegrationEvent
{
    $payment = (object) [
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', $kind . $orderId . $environment), 0, 12),
        'order_local_id' => $orderId,
        'commerce_source' => 'scommerce',
        'connection_id' => '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e99',
        'provider' => 'mock',
        'account_key' => 'acct_demo',
        'ledger_kind' => $kind,
    ];
    $transaction = (object) [
        'fact_id' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', 'fact' . $kind . $orderId . $environment), 0, 12),
        'uuid' => '0192a4f0-7c1e-7d3a-9b1e-' . substr(hash('sha256', 'tx' . $kind . $orderId . $environment), 0, 12),
        'provider_fact_id' => 'pi_demo_' . $kind,
        'amount_minor' => 5000,
        'currency' => 'EUR',
        'method_code' => 'card',
    ];
    $context = new ExecutionContext($environment, $payment->connection_id, 'acct_demo', '0192a4f0-7c1e-7d3a-9b1e-3f5c2a1d4e02', 'user-7');

    return PaymentCaptured::event($payment, $transaction, $context, IntegrationEvent::newId(), '2026-12-07T10:05:00.000Z', '2026-12-07T10:05:00.100Z');
}

/** The view a consumer gets in production: the event through its minimisation policy as installed in config. */
function avoucherView(Container $app, IntegrationEvent $event, string $consumerId = AVOUCHER_LIVE): IntegrationEvent
{
    $minimiser = Minimiser::fromConfig((array) $app['config']->get('cms.settings.aFina.minimisation', []));

    return $minimiser->project(EventRecord::forEvent($event, 1, 'eu', 1), $consumerId)->event;
}

/** The registered consumer of the environment. */
function avoucherSubscriber(Container $app, string $consumerId = AVOUCHER_LIVE): GiftCardSubscriber
{
    $subscriber = $app->make(SubscriptionRegistry::class)->subscriber($consumerId);

    if (!$subscriber instanceof GiftCardSubscriber) {
        throw new RuntimeException("No consumer {$consumerId}.");
    }

    return $subscriber;
}

/** Delivers a capture to the consumer the way `afina:deliver` would. */
function avoucherDeliver(Container $app, IntegrationEvent $event, string $consumerId = AVOUCHER_LIVE): Elcreator\aFina\Delivery\DeliveryOutcome
{
    $subscriber = avoucherSubscriber($app, $consumerId);

    return $subscriber->handle(avoucherView($app, $event, $consumerId));
}

function avoucherMailer(Container $app): AvoucherFakeMailer
{
    return $app->make(MailerInterface::class);
}

function avoucherCaught(callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('Expected an exception.');
}

/** Every value of every row of the aVoucher and kernel tables, as one string. */
function avoucherDatabaseDump(): string
{
    $db = Illuminate\Support\Facades\DB::connection();
    $out = '';

    foreach ($db->select("SELECT name FROM sqlite_master WHERE type = 'table'") as $table) {
        foreach ($db->table($table->name)->get() as $row) {
            $out .= json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }
    }

    return $out;
}

function avoucherRemoveTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }

    @rmdir($path);
}

/** The visitor of the current request: session id, IP address and the session data of each visitor. */
final class AvoucherVisitor
{
    public static string $session = 'sess-a';
    public static string $ip = '203.0.113.10';

    /** @var array<string, array<string, mixed>> */
    private static array $sessions = [];

    public static function reset(): void
    {
        self::$session = 'sess-a';
        self::$ip = '203.0.113.10';
        self::$sessions = [];
    }

    /** Switches to another visitor, keeping each visitor's $_SESSION apart. */
    public static function as(string $session, string $ip = '203.0.113.10'): void
    {
        self::$sessions[self::$session] = $_SESSION ?? [];
        self::$session = $session;
        self::$ip = $ip;
        $_SESSION = self::$sessions[$session] ?? [];
    }
}

/**
 * A gift card straight in the database, as the issuer stores it.
 *
 * @return array{code: string, id: int}
 */
function avoucherCard(int $minor = 5000, string $environment = 'live', string $currency = 'EUR', ?Carbon\CarbonInterface $expires = null): array
{
    static $unit = 0;
    $codes = app(Elcreator\aVoucher\Codes\CodeRepository::class);
    $codes->warmUp();
    $issued = $codes->create(Elcreator\aVoucher\Codes\CodeType::GIFT_CARD, 'shop', $environment, $expires);
    $now = Carbon\Carbon::now();

    Illuminate\Support\Facades\DB::table('avoucher_gift_cards')->insert([
        'code_id' => $issued->id, 'environment' => $environment, 'amount_minor' => $minor, 'currency' => $currency, 'balance_minor' => $minor,
        'order_source' => 'scommerce', 'order_local_id' => '900', 'line_key' => 'card-' . ++$unit, 'unit_index' => 1, 'customer_id' => null,
        'event_id' => '0192a4f0-7c1e-7d3a-9b1e-000000000001', 'mailed_at' => null, 'created_at' => $now, 'updated_at' => $now,
    ]);

    return ['code' => $issued->code, 'id' => $issued->id];
}

/** @return object the card row with its code */
function avoucherCardRow(int $codeId): object
{
    return Illuminate\Support\Facades\DB::table('avoucher_gift_cards')->where('code_id', $codeId)->first();
}

function avoucherRedeemer(): Elcreator\aVoucher\Redemption\GiftCardRedeemer
{
    return app(Elcreator\aVoucher\Redemption\GiftCardRedeemer::class);
}


/** Sets the site's time zone as the CMS does at boot, for PHP too. Reset PHP's with `date_default_timezone_set()`. */
function avoucherZone(string $zone): void
{
    AvoucherTestCore::$config['site_timezone'] = $zone;
    date_default_timezone_set($zone);
}

const AVOUCHER_PAGE_MODULES = '/manager/modules/';

function avoucherPageBoot(array $config = []): AvoucherTestContainer
{
    $app = avoucherBoot($config);
    $app->singleton(\Elcreator\aFina\Manager\PackageTabs::class);
    (new \Elcreator\aVoucher\aVoucherServiceProvider($app))->boot();
    avoucherPageManager(\Elcreator\aFina\Security\Permissions::VIEW, \Elcreator\aFina\Security\Permissions::MANAGE);

    return $app;
}

function avoucherPageManager(string ...$permissions): void
{
    AvoucherTestCore::$manager = 5;
    AvoucherTestCore::$permissions = $permissions;
    $_SESSION['mgrRole'] = 2;
}

/** @return array{id: int, uuid: string, code: string} */
function avoucherPageCard(int $minor = 5000, string $expired = '2026-12-01 09:00:00', string $environment = 'live'): array
{
    $card = avoucherCard($minor, $environment, 'EUR', \Carbon\Carbon::parse($expired));

    return $card + ['uuid' => (string) \Illuminate\Support\Facades\DB::table('avoucher_codes')->where('id', $card['id'])->value('uuid')];
}

/** The tab as aFina's module renders it. */
function avoucherPage(array $query = []): string
{
    $filters = \Elcreator\aFina\Manager\ModuleController::filters(\Elcreator\aVoucher\Manager\VoucherTab::KEY, $query);

    return (app(\Elcreator\aFina\Manager\PackageTabs::class)->get(\Elcreator\aVoucher\Manager\VoucherTab::KEY)->render)($filters,
        new \Elcreator\aFina\Manager\Ui(app('translator'), AVOUCHER_PAGE_MODULES . md5('aFina'), 'csrf-demo', \Elcreator\aVoucher\Manager\VoucherTab::KEY, $filters));
}

/** Posts a form to the module's own routes, mounted as the core mounts them. */
function avoucherPagePost(string $path, array $form): \Illuminate\Http\RedirectResponse
{
    $app = Illuminate\Container\Container::getInstance();
    $router = new \Illuminate\Routing\Router(new \Illuminate\Events\Dispatcher($app), $app);
    $app->instance('router', $router);
    Illuminate\Support\Facades\Route::clearResolvedInstances();
    $router->prefix(AVOUCHER_PAGE_MODULES . md5('aVoucher'))->group($app->modules[0]['file']);

    $request = \Illuminate\Http\Request::create(AVOUCHER_PAGE_MODULES . md5('aVoucher') . '/' . $path, 'POST', $form);
    $app->instance(\Illuminate\Http\Request::class, $request);

    return $router->dispatch($request);
}

/** The fields of the release form as the page shows them. */
function avoucherPageForm(string $uuid, array $change = []): array
{
    preg_match_all('/<input type="hidden" name="([a-z_]+)" value="([^"]*)">/', explode('</form>', avoucherPage(['release' => $uuid]))[0], $m);

    return $change + array_map('html_entity_decode', array_combine($m[1], $m[2])) + ['reason' => 'Accountant agreed', 'confirm' => '1'];
}

function avoucherPageQuery(\Illuminate\Http\RedirectResponse $response): array
{
    [$path, $query] = explode('?', $response->getTargetUrl());
    expect($path)->toEndWith('/modules/' . md5('aFina'))->and($response->getStatusCode())->toBe(303);
    parse_str($query, $out);

    return $out;
}
