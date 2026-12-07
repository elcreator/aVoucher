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
