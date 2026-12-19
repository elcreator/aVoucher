<?php

namespace AvoucherTests\Fake;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Stand-in for the sCommerce order model: same table and casts, no sCommerce needed. */
class FakeOrder extends Model
{
    use SoftDeletes;

    protected $table = 's_orders';
    protected $guarded = [];
    protected $casts = ['user_info' => 'array', 'products' => 'array', 'meta' => 'array', 'payment_info' => 'array'];
}

/** The order model as the promo bridge sees it: also lines, delivery, totals and the status constants. */
class FakePromoOrder extends FakeOrder
{
    public const PAYMENT_STATUS_PAID = 3;
    public const ORDER_STATUS_CANCELED = 9;

    protected $casts = ['user_info' => 'array', 'products' => 'array', 'meta' => 'array', 'payment_info' => 'array', 'delivery_info' => 'array', 'totals' => 'array'];
}

/** The order model of sCommerce after 1.4.2: it says whether money may still be collected. Values as in sOrder. */
class FakeUpdatedOrder extends FakeOrder
{
    public const PAYMENT_STATUS_PARTIALLY_PAID = 2;
    public const PAYMENT_STATUS_PAID = 3;
    public const PAYMENT_STATUS_REFUND_REQUESTED = 5;
    public const PAYMENT_STATUS_REFUNDED = 6;
    public const PAYMENT_STATUS_PARTIALLY_REFUNDED = 7;
    public const PAYMENT_STATUS_DISPUTED = 8;
    public const PAYMENT_STATUS_AUTHORIZED = 11;
    public const PAYMENT_STATUS_PENDING_VERIFICATION = 12;

    public function allowsPaymentCollection(): bool
    {
        return !$this->trashed() && !in_array((int) $this->status, [0, 9, 12], true);
    }
}
