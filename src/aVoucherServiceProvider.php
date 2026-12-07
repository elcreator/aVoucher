<?php

namespace Elcreator\aVoucher;

use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aVoucher\Codes\CodeGenerator;
use Elcreator\aVoucher\Codes\CodeRepository;
use Elcreator\aVoucher\Codes\CodeVault;
use Elcreator\aVoucher\Codes\Journal;
use Elcreator\aVoucher\Codes\Keys;
use Elcreator\aVoucher\Codes\KeyStore;
use Elcreator\aVoucher\Console\GiftCardsCommand;
use Elcreator\aVoucher\Console\RecipientEraseCommand;
use Elcreator\aVoucher\Console\ReleaseHoldsCommand;
use Elcreator\aVoucher\Delivery\CardPresenter;
use Elcreator\aVoucher\Delivery\EvoMailer;
use Elcreator\aVoucher\Delivery\GiftCardMailer;
use Elcreator\aVoucher\Delivery\GuestLinks;
use Elcreator\aVoucher\Delivery\MailerInterface;
use Elcreator\aVoucher\GiftCards\GiftCardIssuer;
use Elcreator\aVoucher\GiftCards\GiftCardRepository;
use Elcreator\aVoucher\GiftCards\GiftCardSettings;
use Elcreator\aVoucher\GiftCards\GiftCardSubscriber;
use Elcreator\aVoucher\GiftCards\GiftCardVoids;
use Elcreator\aVoucher\Manager\ManagerActions;
use Elcreator\aVoucher\Orders\OrderSource;
use Elcreator\aVoucher\Privacy\RecipientData;
use Elcreator\aVoucher\Privacy\RecipientResolver;
use Elcreator\aVoucher\Redemption\AttemptLimiter;
use Elcreator\aVoucher\Redemption\CheckoutSession;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Elcreator\aVoucher\Redemption\GiftCardRefunds;
use Elcreator\aVoucher\Redemption\RedeemSettings;
use Elcreator\aVoucher\SCommerce\GiftCardBridge;
use Elcreator\aVoucher\Storefront\CodesSnippet;
use Elcreator\aVoucher\Storefront\GiftCardController;
use Elcreator\aVoucher\Storefront\GiftCardSnippet;
use Elcreator\aVoucher\Storefront\GuestLinkController;
use Elcreator\aVoucher\Storefront\Storefront;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Psr\Log\LoggerInterface;

/**
 * Gift cards (and later promo codes) on the aFina kernel. Issuing reaches the shop only through
 * aFina's order provider bindings; paying with a card at checkout is the sCommerce bridge, wired
 * only behind the capability check.
 */
class aVoucherServiceProvider extends ServiceProvider
{
    /** Translation and view namespace, and the config key under `cms.settings`. */
    public const NAME = 'aVoucher';
    public const VERSION = '0.2.0';

    /** Classes the gift card payment needs; the bridge is wired only when all exist (and PHP 8.4). */
    public const SCOMMERCE_CLASSES = [
        'Seiger\sCommerce\Models\sOrder',
        'Seiger\sCommerce\Payment\BasePaymentMethod',
        'Seiger\sCommerce\Payment\PaymentFlow',
        'Seiger\sCommerce\Payment\LedgerEntry',
        'Seiger\sCommerce\Interfaces\InstallmentPaymentMethodInterface',
        // aFina's sCommerce payment bridge (K18): its ledger amount helpers.
        'Elcreator\aFina\SCommerce\Payments\SCommerceLedger',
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
        $this->app->singleton(GiftCardBalance::class);
        $this->app->singleton(GiftCardRefunds::class);
        $this->app->singleton(GiftCardRedeemer::class, static fn ($app) => new GiftCardRedeemer(
            $app->make(CodeRepository::class),
            $app->make(GiftCardBalance::class),
            $app->make(AttemptLimiter::class),
            $app->make(CheckoutSession::class),
            $app->make(RedeemSettings::class),
            static fn () => $app->make(Keys::class),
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
        if (!(bool) $app['config']->get('cms.settings.' . self::NAME . '.enable', true)) {
            return;
        }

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
        $this->commands([GiftCardsCommand::class, RecipientEraseCommand::class, ReleaseHoldsCommand::class]);

        if ($this->app->bound('router')) {
            $this->loadRoutesFrom(dirname(__DIR__) . '/routes/web.php');
        }

        $this->registerSnippets();

        if (self::scommerceSupported()) {
            GiftCardBridge::register($this->app);
        }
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
