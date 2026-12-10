<?php

namespace Elcreator\aVoucher\Storefront;

use Elcreator\aVoucher\Redemption\GiftCardRedeemer;
use Illuminate\Contracts\View\Factory as ViewFactory;

/**
 * `[!aVoucherGiftCard!]` in the cart or checkout: the code field and the cards entered in this
 * session. Always uncached. Renders `aVoucher::giftcard`, which a theme overrides in
 * `views/vendor/aVoucher/giftcard.blade.php`.
 */
final class GiftCardSnippet
{
    public const VIEW = 'aVoucher::giftcard';

    /** @param \Closure(): string $siteUrl @param \Closure(): string $token the CSRF token, '' for none */
    public function __construct(private GiftCardRedeemer $redeemer, private ViewFactory $views, private \Closure $siteUrl, private \Closure $token)
    {
    }

    public function __invoke(array $params = []): string
    {
        if ($this->redeemer->releaseWhenDisabled()) {
            return '';
        }

        $base = rtrim(($this->siteUrl)(), '/') . '/avoucher/giftcard';

        return $this->views->make(self::VIEW, [
            'cards' => GiftCardController::present($this->redeemer->holds()),
            'flash' => $this->redeemer->session()->pullFlash(),
            'apply_url' => $base,
            'remove_url' => $base . '/remove',
            'token' => ($this->token)(),
        ])->render();
    }
}
