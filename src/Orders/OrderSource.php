<?php

namespace Elcreator\aVoucher\Orders;

use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aVoucher\GiftCards\IssueFailure;
use Illuminate\Contracts\Container\Container;

/**
 * The shop's orders, found only through the container's OrderProviderInterface binding (aFina binds
 * it to its sCommerce adapter unless another order source bound it first), else a clear failure.
 * Never resolves an unbound class.
 */
final class OrderSource
{
    public function __construct(private Container $app)
    {
    }

    public function available(): bool
    {
        return $this->app->bound(OrderProviderInterface::class);
    }

    /** @throws IssueFailure ORDER_SOURCE_MISSING */
    public function provider(): OrderProviderInterface
    {
        if (!$this->available()) {
            throw new IssueFailure(
                IssueFailure::ORDER_SOURCE_MISSING,
                'No order source is available. Install or enable an order source such as sCommerce, then redeliver.',
            );
        }

        return $this->app->make(OrderProviderInterface::class);
    }
}
