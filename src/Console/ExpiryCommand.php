<?php

namespace Elcreator\aVoucher\Console;

use Elcreator\aVoucher\Accounting\Expiries;
use Illuminate\Console\Command;

/** Records the expiry of cards that expired with money on them, for the accountant. Schedule it once a day. */
class ExpiryCommand extends Command
{
    protected $signature = 'avoucher:giftcards:expiry';

    protected $description = 'Record an expiry liability movement for every expired gift card that still owes money.';

    public function handle(Expiries $expiries): int
    {
        $total = 0;

        do {
            $recorded = $expiries->sweep();
            $total += $recorded;
        } while ($recorded > 0);

        $this->info("[avoucher:giftcards:expiry] recorded {$total} expiry movement(s).");

        return self::SUCCESS;
    }
}
