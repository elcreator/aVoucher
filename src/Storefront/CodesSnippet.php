<?php

namespace Elcreator\aVoucher\Storefront;

use Illuminate\Contracts\View\Factory as ViewFactory;

/**
 * `[!aVoucherCodes!]` on the thank-you page, `[!aVoucherCodes? &for=`account`!]` in the customer
 * account; always uncached, the output is personal. Renders the `aVoucher::codes` partial, which
 * a theme overrides in `views/vendor/aVoucher/codes.blade.php`.
 */
final class CodesSnippet
{
    public const VIEW = 'aVoucher::codes';

    /** @param \Closure(): string $customerId the logged-in web user's id, '' or '0' for none */
    public function __construct(private Storefront $storefront, private ViewFactory $views, private \Closure $customerId)
    {
    }

    /** @param array<string, mixed> $params */
    public function __invoke(array $params = []): string
    {
        $data = ($params['for'] ?? 'thankyou') === 'account'
            ? $this->storefront->account(($this->customerId)())
            : $this->storefront->thankYou();

        return $this->views->make(self::VIEW, $data)->render();
    }
}
