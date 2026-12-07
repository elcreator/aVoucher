<?php

namespace Elcreator\aVoucher\Console;

use Elcreator\aVoucher\Promo\PromoUsage;
use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Illuminate\Console\Command;

/**
 * Frees what abandoned checkouts held: expires gift card holds and promo code reservations past
 * their time, and catches up with missed order events of promo codes (paid orders count their
 * use, cancelled ones give it back). Schedule it, e.g. every 5 minutes.
 */
class ReleaseHoldsCommand extends Command
{
    protected $signature = 'avoucher:giftcards:release-holds';

    protected $description = 'Expire gift card holds and promo code reservations of abandoned checkouts.';

    public function handle(GiftCardBalance $balance, PromoUsage $promos): int
    {
        $total = 0;
        $reservations = 0;

        do {
            $expired = $balance->sweep();
            $total += $expired;
        } while ($expired > 0);

        do {
            $expired = $promos->sweep();
            $reservations += $expired;
        } while ($expired > 0);

        $reconciled = $this->laravel->bound(PromoUsage::RECONCILE) ? ($this->laravel->make(PromoUsage::RECONCILE))() : ['used' => 0, 'cancelled' => 0];

        $this->info("[avoucher:giftcards:release-holds] expired {$total} hold(s) and {$reservations} promo reservation(s); "
            . "counted {$reconciled['used']} and gave back {$reconciled['cancelled']} promo use(s) of orders.");

        return self::SUCCESS;
    }
}
