<?php

namespace Elcreator\aVoucher\Delivery;

use Elcreator\aFina\BuyerMail\PackageMails;
use Illuminate\Container\Container;

/** aFina's transport and log for the e-mails of other packages; null with an aFina that has none. */
final class AfinaMails
{
    public static function find(?Container $app = null): ?PackageMails
    {
        $app ??= Container::getInstance();

        return class_exists(PackageMails::class) && $app->bound(PackageMails::class) ? $app->make(PackageMails::class) : null;
    }
}
