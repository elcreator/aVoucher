<?php

namespace Elcreator\aVoucher\Console;

use Carbon\Carbon;
use Elcreator\aVoucher\Accounting\Expiries;
use Elcreator\aVoucher\Accounting\ExpiryRefused;
use Elcreator\aVoucher\Codes\CodeVault;
use Elcreator\aVoucher\GiftCards\GiftCardRepository;
use Illuminate\Console\Command;

/**
 * Expired cards that still owe money: lists them (`accounting.expiry_release` = manual) or releases
 * them all (automatic; schedule it once a day). `--release` releases one after a person confirmed the amount.
 */
class ExpiryCommand extends Command
{
    private const PAGE = 200;

    protected $signature = 'avoucher:giftcards:expiry
        {--release= : Release what this expired card owes (card id from the list), after a confirmation}
        {--actor= : Who releases it (required with --release; recorded with the movement)}
        {--reason= : Optional reason, kept in the journal}';

    protected $description = 'List expired gift cards that still owe money, release one of them, or release all when set to automatic.';

    public function handle(Expiries $expiries, GiftCardRepository $cards): int
    {
        if ($this->option('release') !== null) {
            return $this->release($expiries, trim((string) $this->option('release')), trim((string) $this->option('actor')));
        }

        if (!$expiries->automatic()) {
            return $this->pending($cards);
        }

        $total = 0;

        do {
            $recorded = $expiries->sweep();
            $total += $recorded;
        } while ($recorded > 0);

        $this->info("[avoucher:giftcards:expiry] recorded {$total} expiry movement(s).");

        return self::SUCCESS;
    }

    private function pending(GiftCardRepository $cards): int
    {
        $total = 0;

        do {
            $rows = $cards->expiredOwing(null, self::PAGE, $total);

            foreach ($rows as $row) {
                $this->line(sprintf('%s  %s  %s  expired %s  %s', $row->uuid, CodeVault::mask((string) $row->code_last4), Expiries::money((int) $row->owed_minor, (string) $row->currency),
                    Carbon::parse($row->expires_at)->toDateString(), $row->environment));
            }

            $total += count($rows);
        } while (count($rows) === self::PAGE);

        $this->info("[avoucher:giftcards:expiry] {$total} expired card(s) still owe money; nothing was released."
            . ($total > 0 ? ' Release one with --release=<card id> --actor=<who>.' : ''));

        return self::SUCCESS;
    }

    private function release(Expiries $expiries, string $card, string $actor): int
    {
        if ($actor === '') {
            $this->error('Say who releases the card with --actor.');

            return self::FAILURE;
        }

        try {
            $quote = $expiries->quote($card);

            // Without a person to answer (--no-interaction) the answer is no.
            if (!$this->confirm("Release {$quote['owed']} of the card {$quote['code']}, expired on {$quote['expired_on']}? This cannot be undone; the holder's balance stays.")) {
                $this->warn('Nothing was released.');

                return self::FAILURE;
            }

            $expiries->release($card, $quote['owed_minor'], $quote['expired_on'], $actor, (string) $this->option('reason'));
        } catch (ExpiryRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Released {$quote['owed']} of the card {$quote['code']}.");

        return self::SUCCESS;
    }
}
