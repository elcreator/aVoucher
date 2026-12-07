<?php

namespace Elcreator\aVoucher\Console;

use Elcreator\aVoucher\GiftCards\IssueFailure;
use Elcreator\aVoucher\Manager\ManagerActions;
use Illuminate\Console\Command;

/** Lists the gift cards of an order (last 4 characters only) and resends their email. */
class GiftCardsCommand extends Command
{
    protected $signature = 'avoucher:giftcards
        {order : Local order id}
        {--source=scommerce : Order source}
        {--resend : Email the same codes again; nothing new is issued}
        {--actor=console : Who asked for the resend (recorded in the journal)}';

    protected $description = 'List the gift cards of an order and resend their email.';

    public function handle(ManagerActions $actions): int
    {
        $source = (string) $this->option('source');
        $order = (string) $this->argument('order');
        $rows = $actions->list($source, $order);

        foreach ($rows as $row) {
            $this->line(sprintf('%s  %s  %s  %s  %s', $row['code'], $row['amount_text'], $row['status'], $row['environment'], $row['mailed'] ? 'mailed' : 'not mailed'));
        }

        if ($rows === []) {
            $this->warn('The order has no gift cards.');

            return self::FAILURE;
        }

        if ($this->option('resend')) {
            try {
                $this->info('Emailed ' . $actions->resend($source, $order, (string) $this->option('actor')) . ' card(s).');
            } catch (IssueFailure $e) {
                $this->error($e->text());

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
