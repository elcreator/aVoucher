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
use Elcreator\aVoucher\Storefront\CodesSnippet;
use Elcreator\aVoucher\Storefront\GuestLinkController;
use Elcreator\aVoucher\Storefront\Storefront;
use EvolutionCMS\ServiceProvider;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Psr\Log\LoggerInterface;

/**
 * Gift cards (and later promo codes) on the aFina kernel. Depends on the kernel only: the shop
 * is reached through aFina's order provider bindings, never through sCommerce classes.
 */
class aVoucherServiceProvider extends ServiceProvider
{
    /** Translation and view namespace, and the config key under `cms.settings`. */
    public const NAME = 'aVoucher';
    public const VERSION = '0.1.0';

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
        $this->commands([GiftCardsCommand::class, RecipientEraseCommand::class]);

        if ($this->app->bound('router')) {
            $this->loadRoutesFrom(dirname(__DIR__) . '/routes/web.php');
        }

        $this->registerSnippets();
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
    }
}
