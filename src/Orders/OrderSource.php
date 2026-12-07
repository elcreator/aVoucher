<?php

namespace Elcreator\aVoucher\Orders;

use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aVoucher\GiftCards\IssueFailure;
use Illuminate\Contracts\Container\Container;

/**
 * The shop's orders, found only through container bindings: a bound OrderProviderInterface (aFina
 * binds it to its sCommerce adapter since K37), else the bare aFina sCommerce adapter that older
 * aFina versions bind alone, else a clear failure. Never resolves an unbound class. The adapter
 * fallback can go once composer requires an aFina release with the interface binding.
 */
final class OrderSource
{
    public const SCOMMERCE_ADAPTER = 'Elcreator\aFina\SCommerce\SCommerceAdapter';

    public function __construct(private Container $app)
    {
    }

    public function available(): bool
    {
        return $this->binding() !== null;
    }

    /** @throws IssueFailure ORDER_SOURCE_MISSING */
    public function provider(): OrderProviderInterface
    {
        $id = $this->binding() ?? throw new IssueFailure(
            IssueFailure::ORDER_SOURCE_MISSING,
            'No order source is available. Install or enable an order source such as sCommerce, then redeliver.',
        );

        return $this->app->make($id);
    }

    private function binding(): ?string
    {
        return match (true) {
            $this->app->bound(OrderProviderInterface::class) => OrderProviderInterface::class,
            $this->app->bound(self::SCOMMERCE_ADAPTER) => self::SCOMMERCE_ADAPTER,
            default => null,
        };
    }
}
