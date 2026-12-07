<?php

namespace Elcreator\aVoucher\Storefront;

use Elcreator\aVoucher\Promo\Basket;
use Elcreator\aVoucher\Promo\PromoRedeemer;
use Illuminate\Contracts\View\Factory as ViewFactory;

/**
 * `[!aVoucherPromo!]` in the cart or checkout: the promo code field and the codes entered in
 * this session, with their discount on the cart. Always uncached. Renders `aVoucher::promo`,
 * which a theme overrides in `views/vendor/aVoucher/promo.blade.php`.
 */
final class PromoSnippet
{
    public const VIEW = 'aVoucher::promo';

    /**
     * @param \Closure(): string $siteUrl
     * @param \Closure(): string $token the CSRF token, '' for none
     * @param \Closure(): ?Basket|null $cart
     */
    public function __construct(private PromoRedeemer $redeemer, private ViewFactory $views, private \Closure $siteUrl, private \Closure $token, private ?\Closure $cart = null)
    {
    }

    public function __invoke(array $params = []): string
    {
        $base = rtrim(($this->siteUrl)(), '/') . '/avoucher/promo';

        try {
            $cart = $this->cart === null ? null : ($this->cart)();
        } catch (\Throwable) {
            $cart = null;
        }

        return $this->views->make(self::VIEW, [
            'promos' => PromoController::present($this->redeemer, $cart),
            'flash' => $this->redeemer->session()->pullFlash(PromoController::FLASH),
            'apply_url' => $base,
            'remove_url' => $base . '/remove',
            'token' => ($this->token)(),
        ])->render();
    }
}
