<?php

namespace Elcreator\aVoucher\Console;

use Elcreator\aVoucher\Redemption\GiftCardBalance;
use Illuminate\Console\Command;

/** Frees the money of checkouts that were abandoned: expires every hold past its time. Schedule it, e.g. every 5 minutes. */
class ReleaseHoldsCommand extends Command
{
    protected $signature = 'avoucher:giftcards:release-holds';

    protected $description = 'Expire gift card holds of abandoned checkouts.';

    public function handle(GiftCardBalance $balance): int
    {
        $total = 0;

        do {
            $expired = $balance->sweep();
            $total += $expired;
        } while ($expired > 0);

        $this->info("[avoucher:giftcards:release-holds] expired {$total} hold(s).");

        return self::SUCCESS;
    }
}
