<?php

namespace Elcreator\aVoucher;

use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Manager\PackageTabs;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aVoucher\Accounting\Expiries;
use Elcreator\aVoucher\Accounting\LiabilityLedger;
use Elcreator\aVoucher\Accounting\Treatments;
use Elcreator\aVoucher\Accounting\VoucherCapabilities;
use Elcreator\aVoucher\Codes\CodeGenerator;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeVault;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Codes\Keys;
use Elcreator\aVoucher\Codes\KeyStore;
use Elcreator\aVoucher\Console\ExpiryCommand;
use Elcreator\aVoucher\Console\GiftCardsCommand;
use Elcreator\aVoucher\Console\PromoCreateCommand;
use Elcreator\aVoucher\Console\PromoDisableCommand;
use Elcreator\aVoucher\Console\PromoGenerateCommand;
use Elcreator\aVoucher\Console\PromoStatsCommand;
use Elcreator\aVoucher\Console\RecipientEraseCommand;
use Elcreator\aVoucher\Console\ReleaseHoldsCommand;
use Elcreator\aVoucher\Delivery\CardPresenter;
use Elcreator\aVoucher\Delivery\EvoMailer;
use Elcreator\aVoucher\Delivery\AfinaMails;
use Elcreator\aVoucher\Delivery\GiftCardMailer;
use Elcreator\aVoucher\Delivery\GuestLinks;
use Elcreator\aVoucher\Delivery\MailerInterface;
use Elcreator\aVoucher\GiftCards\GiftCardIssuer;
use Elcreator\aVoucher\GiftCards\GiftCardRepository;
use Elcreator\aVoucher\GiftCards\GiftCardSettings;
use Elcreator\aVoucher\GiftCards\GiftCardSubscriber;
use Elcreator\aVoucher\GiftCards\GiftCardVoids;
use Elcreator\aVoucher\Hooks\EdgeBypass;
use Elcreator\aVoucher\Manager\ManagerActions;
use Elcreator\aVoucher\Manager\VoucherTab;
use Elcreator\aVoucher\Orders\OrderSource;
use Elcreator\aVoucher\Privacy\RecipientData;
use Elcreator\aVoucher\Privacy\SubjectListener;
use Elcreator\aVoucher\Promo\DiscountCalculator;
use Elcreator\aVoucher\Promo\PromoRedeemer;
use Elcreator\aVoucher\Promo\PromoRepository;
use Elcreator\aVoucher\Promo\PromoSettings;
use Elcreator\aVoucher\Promo\PromoUsage;
use Elcreator\aVoucher\Privacy\RecipientResolver;
use Elcreator\aVoucher\Redemption\AttemptLimiter;
use Elcreator\aVoucher\Redemption\CheckoutSession;
use Elcreator\aVoucher\Redemption\FinanceRefunds;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Elcreator\aVoucher\Redemption\GiftCardRefunds;
use Elcreator\aVoucher\Redemption\RedeemSettings;
use Elcreator\aVoucher\SCommerce\GiftCardBridge;
use Elcreator\aVoucher\SCommerce\OrderPay;
use Elcreator\aVoucher\SCommerce\PromoBridge;
use Elcreator\aVoucher\Storefront\CodesSnippet;
use Elcreator\aVoucher\Storefront\GiftCardController;
use Elcreator\aVoucher\Storefront\GiftCardSnippet;
use Elcreator\aVoucher\Storefront\GuestLinkController;
use Elcreator\aVoucher\Storefront\PromoController;
use Elcreator\aVoucher\Storefront\OrderPayController;
use Elcreator\aVoucher\Storefront\OrderPaySnippet;
use Elcreator\aVoucher\Storefront\PromoSnippet;
use Elcreator\aVoucher\Storefront\Storefront;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Psr\Log\LoggerInterface;

/**
 * Gift cards and promo codes on the aFina kernel. Issuing reaches the shop only through aFina's
 * order provider bindings; paying with a card and discounting an order by a promo code are
 * sCommerce bridges, each wired only behind its own capability check.
 */
class aVoucherServiceProvider extends ServiceProvider
{
    /**
     * Manager icon: a Tabler name for 3.6 (check the installed blade-tabler-icons has it: `svg()` throws on one it
     * lacks) and Font Awesome 5 for 3.5. The module is hidden (its page is a tab of aFina's), so no menu shows it yet.
     */
    public const MODULE_ICON = 'tabler-gift-card';
    public const MODULE_ICON_FALLBACK = 'fa fa-gift';

    /** Translation and view namespace, and the config key under `cms.settings`. */
    public const NAME = 'aVoucher';
    public const VERSION = '0.7.0';

    /** String events aVoucher answers; it fires `aVoucher.CodeRejected` (Hooks\CodeRejected). */
    public const COLLECT_BYPASS = 'aCloudflare.CollectBypass';
    public const SUBJECT_DATA = 'evo.SubjectData';

    /** aFina Finance internal payment source of card payments: PaymentCaptured `provider` and `method_code`. */
    public const PAYMENT_SOURCE = 'giftcard';

    /** Classes the gift card payment needs; the bridge is wired only when all exist (and PHP 8.4). */
    public const SCOMMERCE_CLASSES = [
        'Seiger\sCommerce\Models\sOrder',
        'Seiger\sCommerce\Payment\BasePaymentMethod',
        'Seiger\sCommerce\Payment\PaymentFlow',
        'Seiger\sCommerce\Payment\LedgerEntry',
        'Seiger\sCommerce\Interfaces\InstallmentPaymentMethodInterface',
        // aFina's sCommerce payment bridge (K18): its ledger amount helpers and provider keys.
        'Elcreator\aFina\SCommerce\Payments\SCommerceLedger',
        // aFina Finance internal payment sources (K21): each card payment is a Finance capture.
        'Elcreator\aFina\Finance\Internal\InternalPayments',
    ];

    /** Classes the promo code bridge needs. */
    public const SCOMMERCE_PROMO_CLASSES = [
        'Seiger\sCommerce\Models\sOrder',
        'Seiger\sCommerce\sCommerce',
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aVoucher.php', 'cms.settings.' . self::NAME);

        $config = static fn ($app, string $key, $default = null) => $app['config']->get('cms.settings.' . self::NAME . '.' . $key, $default);

        $this->app->singleton(GiftCardSettings::class, static fn ($app) => GiftCardSettings::fromConfig((array) $app['config']->get('cms.settings.' . self::NAME, [])));
        $this->app->singleton(Keys::class, static function ($app) use ($config) {
            $key = trim((string) $config($app, 'key', ''));

            return $key !== '' ? Keys::fromEncoded($key) : Keys::fromRaw((new KeyStore($app->make(Crypt::class)))->master());
        });
        $this->app->singleton(Journal::class);
        $this->app->singleton(Treatments::class);
        $this->app->singleton(LiabilityLedger::class, static fn ($app) => new LiabilityLedger(
            $app->make(Treatments::class), LiabilityLedger::mappingsFromConfig($config($app, 'accounting.mappings', [])),
        ));
        $this->app->singleton(Expiries::class, static fn ($app) => new Expiries(
            $app->make(LiabilityLedger::class), $app->make(Journal::class), Expiries::mode($config($app, 'accounting.expiry_release')),
        ));
        $this->app->singleton(CodeGenerator::class, static fn ($app) => new CodeGenerator((int) $config($app, 'codes.length', 16), (int) $config($app, 'codes.group', 4)));
        $this->app->singleton(CodeVault::class, static fn ($app) => new CodeVault(static fn () => $app->make(Keys::class), $app->make(Crypt::class)));
        $this->app->singleton(CodeRepository::class);
        $this->app->singleton(GiftCardRepository::class);
        $this->app->singleton(RecipientResolver::class, static fn ($app) => new RecipientResolver($app->make(GiftCardSettings::class)->recipientFields));
        $this->app->singleton(RecipientData::class, static fn ($app) => new RecipientData($app->make(Crypt::class), static fn () => $app->make(Keys::class), $app->make(Journal::class)));
        $this->app->singleton(GiftCardIssuer::class);
        $this->app->singleton(GiftCardVoids::class);
        $this->app->singleton(CardPresenter::class);
        $this->app->singleton(GuestLinks::class, static fn ($app) => new GuestLinks(static fn () => $app->make(Keys::class)));
        $this->app->singleton(OrderSource::class, static fn ($app) => new OrderSource($app));

        if (!$this->app->bound(MailerInterface::class)) {
            $this->app->singleton(MailerInterface::class, EvoMailer::class);
        }

        $this->app->singleton(GiftCardMailer::class, static fn ($app) => new GiftCardMailer(
            $app->make(MailerInterface::class),
            $app->make(GiftCardRepository::class),
            $app->make(CardPresenter::class),
            $app->make(GuestLinks::class),
            $app->make(RecipientData::class),
            $app->make(ViewFactory::class),
            $app->make(Journal::class),
            $app->make(GiftCardSettings::class),
            static fn (): array => ['name' => (string) evo()->getConfig('site_name', ''), 'url' => (string) evo()->getConfig('site_url', '')],
            static fn () => AfinaMails::find($app),
        ));
        $this->app->singleton(RedeemSettings::class, static fn ($app) => RedeemSettings::fromConfig((array) $app['config']->get('cms.settings.' . self::NAME, [])));
        $this->app->singleton(AttemptLimiter::class, static fn ($app) => new AttemptLimiter(static fn () => $app->make(Keys::class), $app->make(RedeemSettings::class)));
        $this->app->singleton(CheckoutSession::class, static fn ($app) => new CheckoutSession(
            static fn (): string => session_status() === PHP_SESSION_ACTIVE ? (string) session_id() : '',
            static function () use ($app): string {
                try {
                    // The request resolves trusted proxies the way the site configured them.
                    return $app->bound('request') ? (string) $app->make('request')->ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
                } catch (\Throwable) {
                    return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
                }
            },
        ));
        $this->app->singleton(GiftCardBalance::class, static fn ($app) => new GiftCardBalance(
            $app->make(Journal::class), $app->make(LiabilityLedger::class), static fn (): ?FinanceRefunds => FinanceRefunds::find($app),
        ));
        $this->app->singleton(GiftCardRefunds::class);
        $this->app->singleton(GiftCardRedeemer::class, static fn ($app) => new GiftCardRedeemer(
            $app->make(CodeRepository::class),
            $app->make(GiftCardBalance::class),
            $app->make(AttemptLimiter::class),
            $app->make(CheckoutSession::class),
            $app->make(RedeemSettings::class),
            static fn () => $app->make(Keys::class),
            static fn (): bool => !$app->bound(GiftCardRedeemer::METHOD_ACTIVE) || (bool) $app->make(GiftCardRedeemer::METHOD_ACTIVE)(),
        ));
        $this->app->bind(GiftCardController::class, static fn ($app) => new GiftCardController(
            $app->make(GiftCardRedeemer::class),
            $app->bound(GiftCardRedeemer::CART_CURRENCY) ? $app->make(GiftCardRedeemer::CART_CURRENCY) : null,
        ));
        $this->app->bind(GiftCardSnippet::class, static fn ($app) => new GiftCardSnippet(
            $app->make(GiftCardRedeemer::class),
            $app->make(ViewFactory::class),
            static fn (): string => (string) evo()->getConfig('site_url', '/'),
            static function (): string {
                try {
                    return function_exists('csrf_token') ? (string) csrf_token() : '';
                } catch (\Throwable) {
                    return '';
                }
            },
        ));
        $this->app->bind(OrderPayController::class, static fn ($app) => new OrderPayController($app->bound(OrderPay::class) ? $app->make(OrderPay::class) : null));
        $this->app->bind(OrderPaySnippet::class, static fn ($app) => new OrderPaySnippet(
            $app->bound(OrderPay::class) ? $app->make(OrderPay::class) : null,
            $app->make(ViewFactory::class),
            static fn (): mixed => request()->input('order'),
            static fn (): string => (string) evo()->getConfig('site_url', '/'),
            static function (): string {
                try {
                    return function_exists('csrf_token') ? (string) csrf_token() : '';
                } catch (\Throwable) {
                    return '';
                }
            },
        ));
        $this->app->singleton(PromoSettings::class, static fn ($app) => PromoSettings::fromConfig((array) $app['config']->get('cms.settings.' . self::NAME, [])));
        $this->app->singleton(DiscountCalculator::class);
        $this->app->singleton(PromoUsage::class);
        $this->app->singleton(PromoRepository::class);
        $this->app->singleton(PromoRedeemer::class, static fn ($app) => new PromoRedeemer(
            $app->make(CodeRepository::class),
            $app->make(PromoRepository::class),
            $app->make(PromoUsage::class),
            $app->make(DiscountCalculator::class),
            $app->make(AttemptLimiter::class),
            $app->make(CheckoutSession::class),
            $app->make(PromoSettings::class),
            static fn () => $app->make(Keys::class),
            static fn (): int => (int) evo()->getLoginUserID('web'),
        ));
        $cart = static fn ($app): ?\Closure => $app->bound(PromoRedeemer::CART) ? $app->make(PromoRedeemer::CART) : null;
        $this->app->bind(PromoController::class, static fn ($app) => new PromoController($app->make(PromoRedeemer::class), $cart($app)));
        $this->app->bind(PromoSnippet::class, static fn ($app) => new PromoSnippet(
            $app->make(PromoRedeemer::class),
            $app->make(ViewFactory::class),
            static fn (): string => (string) evo()->getConfig('site_url', '/'),
            static function (): string {
                try {
                    return function_exists('csrf_token') ? (string) csrf_token() : '';
                } catch (\Throwable) {
                    return '';
                }
            },
            $cart($app),
        ));
        $this->app->singleton(Storefront::class);
        $this->app->singleton(ManagerActions::class, static fn ($app) => new ManagerActions(
            $app->make(GiftCardRepository::class),
            $app->make(CardPresenter::class),
            $app->make(OrderSource::class),
            static fn () => $app->make(GiftCardMailer::class),
        ));
        $this->app->bind(CodesSnippet::class, static fn ($app) => new CodesSnippet(
            $app->make(Storefront::class),
            $app->make(ViewFactory::class),
            static fn (): string => (string) evo()->getLoginUserID('web'),
        ));
        $this->app->bind(GuestLinkController::class);

        // Switched off: no payment source, capabilities or event consumers; the data subject listener lives in boot().
        if (!$this->enabled()) {
            return;
        }

        // The source id is reserved on Finance's own registry once it exists, never on a throwaway instance.
        $source = static fn (ProviderRegistry $providers) => $providers->registerInternalSource(self::PAYMENT_SOURCE);

        if ($this->app->resolved(ProviderRegistry::class)) {
            $source($this->app->make(ProviderRegistry::class));
        } else {
            $this->app->afterResolving(ProviderRegistry::class, $source);
        }

        // An aFina before 0.1.85 has no packages without a connection and keeps its own voucher line.
        $capabilities = static function (CapabilityRegistry $registry): void {
            if (method_exists($registry, 'registerPackage')) {
                $registry->registerPackage(VoucherCapabilities::PROVIDER, [CapabilityArea::VOUCHER], VoucherCapabilities::declaration(...));
            }
        };

        if ($this->app->resolved(CapabilityRegistry::class)) {
            $capabilities($this->app->make(CapabilityRegistry::class));
        } else {
            $this->app->afterResolving(CapabilityRegistry::class, $capabilities);
        }

        // Consumers go in when the registry appears: before the delivery worker reads the
        // minimisation policy, and never while the provider registers.
        $subscribe = fn (SubscriptionRegistry $registry, Container $app) => $this->subscribe($registry, $app);

        if ($this->app->resolved(SubscriptionRegistry::class)) {
            $subscribe($this->app->make(SubscriptionRegistry::class), $this->app);
        } else {
            $this->app->afterResolving(SubscriptionRegistry::class, $subscribe);
        }
    }

    /** A live and a test consumer: a test payment issues test cards, a live one live cards. */
    private function subscribe(SubscriptionRegistry $registry, Container $app): void
    {
        $settings = $app->make(GiftCardSettings::class);

        foreach ([CodeRepository::LIVE, CodeRepository::TEST] as $environment) {
            (new GiftCardSubscriber(
                $environment,
                $settings,
                $app->make(OrderSource::class),
                static fn () => $app->make(GiftCardIssuer::class),
                static fn () => $app->make(GiftCardMailer::class),
            ))->register($registry, $app['config']);
        }
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadViewsFrom(dirname(__DIR__) . '/views', self::NAME);
        $this->commands([RecipientEraseCommand::class]);
        $this->registerSubjectListener();

        // Switched off: only the data subject listener and the erase command stay, so erasure and export
        // still cover what was stored while the package was on.
        if (!$this->enabled()) {
            return;
        }

        $this->commands([GiftCardsCommand::class, ReleaseHoldsCommand::class, ExpiryCommand::class,
            PromoCreateCommand::class, PromoGenerateCommand::class, PromoStatsCommand::class, PromoDisableCommand::class]);

        if ($this->app->bound('router')) {
            $this->loadRoutesFrom(dirname(__DIR__) . '/routes/web.php');
        }

        $this->registerManagerTab();
        $this->registerSnippets();
        $this->registerSoftListeners();

        $this->declareElectronicLines();

        if (self::scommerceSupported()) {
            GiftCardBridge::register($this->app);
        }

        if (self::promoSupported()) {
            PromoBridge::register($this->app);
        }

        $this->registerMcpTools();
    }

    /** The gift card tab of aFina's manager module, and its forms' routes under a hidden module of aVoucher. */
    private function registerManagerTab(): void
    {
        if (!class_exists(PackageTabs::class) || !$this->app->bound(PackageTabs::class) || !method_exists($this->app, 'registerRoutingModule')) {
            return;
        }

        try {
            $this->app->make(PackageTabs::class)->register(VoucherTab::KEY, VoucherTab::LABEL, Permissions::VIEW,
                fn (array $filters, Ui $ui): string => (new VoucherTab($this->app))->render($filters, $ui), VoucherTab::FILTERS);
        } catch (\InvalidArgumentException $e) {
            if ($this->app->bound(LoggerInterface::class)) {
                $this->app->make(LoggerInterface::class)->warning('aVoucher: the gift card tab is not registered: ' . $e->getMessage());
            }

            return;
        }

        // Refuses outside the backend; wraps the routes in `mgr` (session, CSRF) and the module ACL.
        $this->app->registerRoutingModule(self::NAME, dirname(__DIR__) . '/routes/manager.php', self::MODULE_ICON_FALLBACK, true);
    }

    /** Tells aFina which lines are gift cards sent by e-mail. An aFina without the registry keeps working as before. */
    private function declareElectronicLines(): void
    {
        $registry = 'Elcreator\\aFina\\Commerce\\ElectronicReasons';

        if (!class_exists($registry) || !class_exists('Elcreator\\aFina\\Commerce\\ElectronicReason')) {
            return;
        }

        $app = $this->app;
        $app->make($registry)->declare(self::NAME, static fn (OrderLine $line): ?string => $app->make(GiftCardSettings::class)->electronicReason($line));
    }

    /** The top-level `enabled` switch (AVOUCHER_ENABLED). */
    private function enabled(): bool
    {
        return (bool) $this->app['config']->get('cms.settings.' . self::NAME . '.enabled', true);
    }

    /** Answers aFina's shared data subject requests, also while the package is off. Once per container. */
    private function registerSubjectListener(): void
    {
        if (!$this->app->bound('events') || $this->app->bound(SubjectListener::class)) {
            return;
        }

        $app = $this->app;
        $listener = new SubjectListener(static fn (): RecipientData => $app->make(RecipientData::class), static fn () => AfinaMails::find($app));
        $app->instance(SubjectListener::class, $listener);
        $app->make('events')->listen(self::SUBJECT_DATA, $listener);
    }

    /** Answers the aCloudflare string event; nobody fires it unless aCloudflare exists. Once per container. */
    private function registerSoftListeners(): void
    {
        if (!$this->app->bound('events') || $this->app->bound(EdgeBypass::class)) {
            return;
        }

        $this->app->instance(EdgeBypass::class, new EdgeBypass());
        $this->app->make('events')->listen(self::COLLECT_BYPASS, $this->app->make(EdgeBypass::class));
    }

    /**
     * Offers aVoucher to AI agents when eMCP (evolution-cms/emcp) is installed, on aFina's shared
     * admin and MCP layer (K23+). A soft dependency: the tool classes extend Laravel MCP's Tool,
     * which exists only alongside eMCP, so without it nothing under Mcp is loaded.
     */
    private function registerMcpTools(): void
    {
        $registry = 'EvolutionCMS\eMCP\Services\ToolRegistry';

        if (!(bool) $this->app['config']->get('cms.settings.' . self::NAME . '.mcp.enabled', true)
            || !interface_exists('EvolutionCMS\eMCP\Contracts\ToolProvider') || !class_exists($registry)
            || !class_exists('Elcreator\aFina\Mcp\CompatWriteGate')) {
            return;
        }

        \Elcreator\aFina\Mcp\Compat::ensure();
        $this->app->make($registry)->register(new Mcp\ToolProvider());
    }

    /**
     * Capability guard of the promo code bridge: PHP 8.4 and the sCommerce order model classes
     * (sCommerce 1.4.2 always has order events). No payment class is needed.
     */
    public static function promoSupported(): bool
    {
        if (PHP_VERSION_ID < 80400) {
            return false;
        }

        foreach (self::SCOMMERCE_PROMO_CLASSES as $class) {
            if (!class_exists($class)) {
                return false;
            }
        }

        return true;
    }

    /** Capability guard: sCommerce needs PHP 8.4. Without it no class of the bridge is loaded. */
    public static function scommerceSupported(): bool
    {
        if (PHP_VERSION_ID < 80400) {
            return false;
        }

        foreach (self::SCOMMERCE_CLASSES as $class) {
            if (!class_exists($class) && !interface_exists($class)) {
                return false;
            }
        }

        return true;
    }

    protected function registerSnippets(): void
    {
        $app = $this->app;

        evo()->addSnippet('aVoucherCodes', static function ($params = []) use ($app): string {
            try {
                return $app->make(CodesSnippet::class)(is_array($params) ? $params : []);
            } catch (\Throwable $e) {
                // The page renders without the codes; the class name says what broke, no data does.
                if ($app->bound(LoggerInterface::class)) {
                    $app->make(LoggerInterface::class)->warning('aVoucher: the codes snippet failed with ' . $e::class);
                }

                return '';
            }
        }, '');

        evo()->addSnippet('aVoucherPromo', static function ($params = []) use ($app): string {
            try {
                return $app->make(PromoSnippet::class)(is_array($params) ? $params : []);
            } catch (\Throwable $e) {
                if ($app->bound(LoggerInterface::class)) {
                    $app->make(LoggerInterface::class)->warning('aVoucher: the promo code snippet failed with ' . $e::class);
                }

                return '';
            }
        }, '');

        evo()->addSnippet('aVoucherOrderPay', static function ($params = []) use ($app): string {
            try {
                return $app->make(OrderPaySnippet::class)(is_array($params) ? $params : []);
            } catch (\Throwable $e) {
                if ($app->bound(LoggerInterface::class)) {
                    $app->make(LoggerInterface::class)->warning('aVoucher: the order pay snippet failed with ' . $e::class);
                }

                return '';
            }
        }, '');

        evo()->addSnippet('aVoucherGiftCard', static function ($params = []) use ($app): string {
            try {
                return $app->make(GiftCardSnippet::class)(is_array($params) ? $params : []);
            } catch (\Throwable $e) {
                if ($app->bound(LoggerInterface::class)) {
                    $app->make(LoggerInterface::class)->warning('aVoucher: the gift card snippet failed with ' . $e::class);
                }

                return '';
            }
        }, '');
    }
}
