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
