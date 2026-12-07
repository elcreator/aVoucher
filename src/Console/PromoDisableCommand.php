<?php

namespace Elcreator\aVoucher\Console;

use Elcreator\aVoucher\Promo\PromoRepository;
use Illuminate\Console\Command;

/** Switches a promotion off: its codes are refused from now on; orders placed with it keep their discount. */
class PromoDisableCommand extends Command
{
    protected $signature = 'avoucher:promo:disable
        {promotion : Promotion id}
        {--reason= : Why (recorded in the journal)}
        {--actor=console : Who disabled it (recorded in the journal)}';

    protected $description = 'Disable a promotion and all its codes.';

    public function handle(PromoRepository $promos): int
    {
        $id = (int) $this->argument('promotion');

        if ($promos->find($id) === null) {
            $this->error('No such promotion.');

            return self::FAILURE;
        }

        $changed = $promos->disable($id, (string) $this->option('actor'), (string) $this->option('reason'));
        $this->info($changed ? "[avoucher:promo:disable] promotion {$id} disabled." : "[avoucher:promo:disable] promotion {$id} was disabled already.");

        return self::SUCCESS;
    }
}
